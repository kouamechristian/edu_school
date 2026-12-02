<?php

namespace App\Tests\Assistant;

use App\Assistant\AgentContext;
use App\Assistant\AgentService;
use App\Assistant\AssistantUnavailableException;
use App\Assistant\SystemPromptBuilder;
use App\Assistant\Tool\AgentToolInterface;
use App\Entity\School;
use App\Entity\SchoolYear;
use App\Entity\User;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AgentServiceTest extends TestCase
{
    /** @var list<array{url: string, headers: list<string>, body: array<string, mixed>, raw: string}> */
    private array $requests = [];

    public function testToolUsePuisReponseFinale(): void
    {
        $tool = new FakeTool('rechercher_test', ['ROLE_DIRECTEUR'], ['nombre' => 3]);

        $service = $this->service([$tool], [
            $this->apiResponse([
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-1'],
                ['type' => 'text', 'text' => 'Je recherche.'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'rechercher_test', 'input' => ['classe' => '6ème A']],
            ], 'tool_use', ['input_tokens' => 100, 'output_tokens' => 20]),
            $this->apiResponse(
                [['type' => 'text', 'text' => 'La 6ème A compte 3 élèves.']],
                'end_turn',
                ['input_tokens' => 150, 'output_tokens' => 10, 'cache_read_input_tokens' => 80],
            ),
        ]);

        $result = $service->ask('Combien d\'élèves en 6ème A ?', [], $this->ctx(['ROLE_DIRECTEUR']));

        self::assertSame('La 6ème A compte 3 élèves.', $result->answer);
        self::assertSame(['rechercher_test'], $result->toolsCalled);
        self::assertSame(2, $result->turns);
        self::assertSame(['input_tokens' => 250, 'output_tokens' => 30, 'cache_read_input_tokens' => 80], $result->usage);
        self::assertSame(330, $result->inputTokens());

        // L'outil a reçu l'entrée du modèle et le contexte serveur.
        self::assertSame([['classe' => '6ème A']], $tool->calls);

        // Requêtes : URL, en-têtes, outils et prompt système.
        self::assertCount(2, $this->requests);
        $first = $this->requests[0];
        self::assertSame('https://api.anthropic.com/v1/messages', $first['url']);
        self::assertContains('x-api-key: sk-test', $first['headers']);
        self::assertContains('anthropic-version: 2023-06-01', $first['headers']);
        self::assertSame('claude-sonnet-5-5', $first['body']['model']);
        self::assertSame(['rechercher_test'], array_column($first['body']['tools'], 'name'));
        self::assertStringContainsString('Collège Test', $first['body']['system']);
        self::assertStringContainsString('2026-2027', $first['body']['system']);
        self::assertStringContainsString('2026-11-25', $first['body']['system']);

        // Second tour : contenu de l'assistant renvoyé tel quel, puis le tool_result.
        $messages = $this->requests[1]['body']['messages'];
        self::assertCount(3, $messages);
        self::assertSame('assistant', $messages[1]['role']);
        self::assertSame('sig-1', $messages[1]['content'][0]['signature']);
        self::assertSame('user', $messages[2]['role']);
        self::assertSame('tool_result', $messages[2]['content'][0]['type']);
        self::assertSame('toolu_1', $messages[2]['content'][0]['tool_use_id']);
        self::assertSame(['nombre' => 3], json_decode($messages[2]['content'][0]['content'], true));
        self::assertArrayNotHasKey('is_error', $messages[2]['content'][0]);
    }

    public function testHistoriqueTexteEnvoyeAvantLaQuestion(): void
    {
        $service = $this->service([], [$this->apiResponse([['type' => 'text', 'text' => 'OK']], 'end_turn')]);

        $service->ask('Et en 5ème ?', [
            ['role' => 'user', 'content' => 'Effectif de la 6ème ?'],
            ['role' => 'assistant', 'content' => '42 élèves.'],
        ], $this->ctx(['ROLE_DIRECTEUR']));

        self::assertSame([
            ['role' => 'user', 'content' => 'Effectif de la 6ème ?'],
            ['role' => 'assistant', 'content' => '42 élèves.'],
            ['role' => 'user', 'content' => 'Et en 5ème ?'],
        ], $this->requests[0]['body']['messages']);
    }

    public function testOutilNonAutoriseNiEnvoyeNiExecute(): void
    {
        $directorOnly = new FakeTool('stats_test', ['ROLE_DIRECTEUR'], ['secret' => 1]);
        $shared = new FakeTool('recherche_test', ['ROLE_DIRECTEUR', 'ROLE_COMPTABLE'], []);

        $service = $this->service([$directorOnly, $shared], [
            // Le modèle tente quand même l'outil qui ne lui a pas été proposé.
            $this->apiResponse([['type' => 'tool_use', 'id' => 'toolu_x', 'name' => 'stats_test', 'input' => []]], 'tool_use'),
            $this->apiResponse([['type' => 'text', 'text' => 'Information indisponible.']], 'end_turn'),
        ]);

        $service->ask('Stats ?', [], $this->ctx(['ROLE_COMPTABLE']));

        self::assertSame(['recherche_test'], array_column($this->requests[0]['body']['tools'], 'name'));
        self::assertSame([], $directorOnly->calls);
        $toolResult = $this->requests[1]['body']['messages'][2]['content'][0];
        self::assertTrue($toolResult['is_error']);
        self::assertStringNotContainsString('secret', $toolResult['content']);
    }

    public function testSansRoleAssistantAucunOutilNestEnvoye(): void
    {
        $service = $this->service([new FakeTool('recherche_test', ['ROLE_DIRECTEUR'], [])], [
            $this->apiResponse([['type' => 'text', 'text' => 'OK']], 'end_turn'),
        ]);

        $ctx = $this->ctx(['ROLE_DIRECTEUR'], withAssistantRole: false);
        $service->ask('Bonjour', [], $ctx);

        self::assertArrayNotHasKey('tools', $this->requests[0]['body']);
    }

    public function testExceptionDOutilRenvoyeeCommeErreurGenerique(): void
    {
        $failing = new FakeTool('outil_casse', ['ROLE_DIRECTEUR'], new \RuntimeException('SQLSTATE[42S02]: table student introuvable'));

        $service = $this->service([$failing], [
            $this->apiResponse([['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'outil_casse', 'input' => ['a' => 1]]], 'tool_use'),
            $this->apiResponse([['type' => 'text', 'text' => 'Désolé.']], 'end_turn'),
        ]);

        $result = $service->ask('Test', [], $this->ctx(['ROLE_DIRECTEUR']));

        self::assertSame('Désolé.', $result->answer);
        $toolResult = $this->requests[1]['body']['messages'][2]['content'][0];
        self::assertTrue($toolResult['is_error']);
        self::assertStringNotContainsString('SQLSTATE', $toolResult['content']);
        self::assertStringNotContainsString('student', $toolResult['content']);
    }

    public function testEntreeVideRenvoyeeCommeObjetJson(): void
    {
        $service = $this->service([new FakeTool('outil_test', ['ROLE_DIRECTEUR'], [])], [
            $this->apiResponse([['type' => 'tool_use', 'id' => 'toolu_3', 'name' => 'outil_test', 'input' => new \stdClass()]], 'tool_use'),
            $this->apiResponse([['type' => 'text', 'text' => 'Fini.']], 'end_turn'),
        ]);

        $service->ask('Test', [], $this->ctx(['ROLE_DIRECTEUR']));

        self::assertStringContainsString('"input":{}', $this->requests[1]['raw']);
    }

    public function testLimiteDeHuitTours(): void
    {
        $responses = [];
        for ($i = 1; $i <= 10; ++$i) {
            $responses[] = $this->apiResponse([['type' => 'tool_use', 'id' => 'toolu_' . $i, 'name' => 'outil_test', 'input' => ['n' => $i]]], 'tool_use');
        }
        $service = $this->service([new FakeTool('outil_test', ['ROLE_DIRECTEUR'], [])], $responses);

        $result = $service->ask('Boucle', [], $this->ctx(['ROLE_DIRECTEUR']));

        self::assertCount(AgentService::MAX_TURNS, $this->requests);
        self::assertCount(AgentService::MAX_TURNS, $result->toolsCalled);
        self::assertStringContainsString('nombre d\'étapes', $result->answer);
    }

    public function testRefusDuModele(): void
    {
        $service = $this->service([], [$this->apiResponse([], 'refusal')]);

        $result = $service->ask('Question', [], $this->ctx(['ROLE_DIRECTEUR']));

        self::assertSame('Je ne peux pas répondre à cette demande.', $result->answer);
    }

    public function testErreurApiSansDetailTechnique(): void
    {
        $service = $this->service([], [
            new MockResponse(json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'messages.0: détail interne']]), ['http_code' => 400]),
        ]);

        try {
            $service->ask('Question', [], $this->ctx(['ROLE_DIRECTEUR']));
            self::fail('Une AssistantUnavailableException était attendue.');
        } catch (AssistantUnavailableException $e) {
            self::assertStringNotContainsString('détail interne', $e->getMessage());
        }
    }

    public function testCleApiManquante(): void
    {
        $service = $this->service([], [], apiKey: '');

        $this->expectException(AssistantUnavailableException::class);
        $service->ask('Question', [], $this->ctx(['ROLE_DIRECTEUR']));
    }

    // ── Outils de test ───────────────────────────────────────────────────

    /**
     * @param list<AgentToolInterface> $tools
     * @param list<MockResponse>       $responses
     */
    private function service(array $tools, array $responses, string $apiKey = 'sk-test'): AgentService
    {
        $this->requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = [
                'url' => $url,
                'headers' => $options['headers'],
                'body' => json_decode($options['body'], true),
                'raw' => $options['body'],
            ];

            return array_shift($responses) ?? new MockResponse('', ['http_code' => 500]);
        });

        return new AgentService($client, $tools, new SystemPromptBuilder(), new NullLogger(), $apiKey, 'claude-sonnet-5-5');
    }

    /**
     * @param list<array<string, mixed>> $content
     * @param array<string, int>         $usage
     */
    private function apiResponse(array $content, string $stopReason, array $usage = ['input_tokens' => 10, 'output_tokens' => 5]): MockResponse
    {
        return new MockResponse(json_encode([
            'id' => 'msg_' . uniqid(),
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-5-5',
            'content' => $content,
            'stop_reason' => $stopReason,
            'usage' => $usage,
        ]), ['http_code' => 200]);
    }

    /**
     * @param list<string> $roles
     */
    private function ctx(array $roles, bool $withAssistantRole = true): AgentContext
    {
        $school = (new School())->setName('Collège Test')->setCode('CT')->setType('COLLEGE');
        $year = (new SchoolYear())->setName('2026-2027');

        return new AgentContext(
            user: new User(),
            school: $school,
            schoolYear: $year,
            roles: array_merge($roles, $withAssistantRole ? ['ROLE_ASSISTANT_IA'] : [], ['ROLE_USER']),
            today: new \DateTimeImmutable('2026-11-25'),
        );
    }
}

/**
 * Outil factice : mémorise ses appels et renvoie un résultat fixe (ou lève une exception).
 */
final class FakeTool implements AgentToolInterface
{
    /** @var list<array<string, mixed>> */
    public array $calls = [];

    /**
     * @param list<string>                     $roles
     * @param array<string, mixed>|\Throwable  $result
     */
    public function __construct(
        private readonly string $name,
        private readonly array $roles,
        private readonly array|\Throwable $result,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return 'Outil de test.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => ['classe' => ['type' => 'string']], 'additionalProperties' => false];
    }

    public function rolesAutorises(): array
    {
        return $this->roles;
    }

    public function execute(array $input, AgentContext $ctx): array
    {
        $this->calls[] = $input;
        if ($this->result instanceof \Throwable) {
            throw $this->result;
        }

        return $this->result;
    }
}
