<?php

namespace App\Assistant;

use App\Assistant\Tool\AgentToolInterface;
use App\Assistant\Tool\InvalidToolInputException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Boucle agent de l'assistant IA (API Messages de Claude, appel HTTP direct).
 *
 * À chaque tour : envoi de la conversation et des outils autorisés pour le rôle de
 * l'utilisateur ; si le modèle demande des outils (stop_reason = tool_use), ils sont
 * exécutés et leurs résultats renvoyés ; la boucle s'arrête dès que stop_reason
 * n'est plus tool_use, ou après MAX_TURNS tours.
 */
class AgentService
{
    public const REQUIRED_ROLE = 'ROLE_ASSISTANT_IA';
    public const MAX_TURNS = 8;

    private const API_URL = 'https://api.anthropic.com/v1/messages';
    private const API_VERSION = '2023-06-01';
    private const MAX_TOKENS = 16000;

    /**
     * Modèles acceptant le repli automatique côté serveur en cas de refus des
     * classifieurs de sécurité (paramètre « fallbacks »).
     */
    private const FALLBACK_MODELS = ['claude-sonnet-5-5', 'claude-opus-5-5', 'claude-opus-5', 'claude-fable-5-1', 'claude-fable-5-2'];
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    private const GENERIC_TOOL_ERROR = 'Erreur interne lors de l\'exécution de l\'outil. Ne réessaie pas avec les mêmes paramètres ; indique à l\'utilisateur que l\'information n\'a pas pu être obtenue.';

    /** @var array<string, AgentToolInterface> */
    private array $tools = [];

    /**
     * @param iterable<AgentToolInterface> $tools
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[AutowireIterator('app.agent_tool')]
        iterable $tools,
        private readonly SystemPromptBuilder $promptBuilder,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(default::ANTHROPIC_API_KEY)%')]
        private readonly ?string $apiKey,
        #[Autowire('%env(default:assistant.default_model:ANTHROPIC_MODEL)%')]
        private readonly string $model,
    ) {
        foreach ($tools as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
        ksort($this->tools);
    }

    /**
     * @param list<array{role: 'user'|'assistant', content: string}> $history échanges texte précédents
     */
    public function ask(string $question, array $history, AgentContext $ctx): AgentResult
    {
        if ($this->apiKey === null || $this->apiKey === '') {
            throw new AssistantUnavailableException('L\'assistant n\'est pas configuré (clé API manquante). Contactez l\'administrateur.');
        }

        $messages = [];
        foreach ($history as $message) {
            $messages[] = ['role' => $message['role'], 'content' => $message['content']];
        }
        $messages[] = ['role' => 'user', 'content' => $question];

        $payload = [
            'model' => $this->model,
            'max_tokens' => self::MAX_TOKENS,
            'system' => $this->promptBuilder->build($ctx),
            'tools' => $this->toolDefinitions($ctx),
            'output_config' => ['effort' => 'medium'],
            // Cache automatique du préfixe (outils + système + historique) d'un tour à l'autre.
            'cache_control' => ['type' => 'ephemeral'],
        ];
        if ($payload['tools'] === []) {
            unset($payload['tools']);
        }
        $headers = [];
        if (in_array($this->model, self::FALLBACK_MODELS, true)) {
            $payload['fallbacks'] = 'default';
            $headers['anthropic-beta'] = self::FALLBACK_BETA;
        }

        $usage = [];
        $toolsCalled = [];

        for ($turn = 1; $turn <= self::MAX_TURNS; ++$turn) {
            $response = $this->callApi($payload + ['messages' => $messages], $headers);
            $this->addUsage($usage, $response['usage'] ?? []);

            $content = is_array($response['content'] ?? null) ? $response['content'] : [];
            $stopReason = $response['stop_reason'] ?? null;

            $toolUses = array_values(array_filter($content, static fn ($b) => is_array($b) && ($b['type'] ?? null) === 'tool_use'));
            if ($stopReason !== 'tool_use' || $toolUses === []) {
                return new AgentResult($this->finalText($content, $stopReason), $toolsCalled, $usage, $turn);
            }

            // Le contenu de l'assistant (y compris les blocs de réflexion) est renvoyé tel quel.
            $messages[] = ['role' => 'assistant', 'content' => $this->normalizeContent($content)];

            // Tous les résultats d'un même tour vont dans UN seul message utilisateur.
            $results = [];
            foreach ($toolUses as $block) {
                $toolsCalled[] = (string) ($block['name'] ?? '?');
                $results[] = $this->runTool($block, $ctx);
            }
            $messages[] = ['role' => 'user', 'content' => $results];
        }

        $this->logger->warning('Assistant IA : limite de tours atteinte', ['tours' => self::MAX_TURNS, 'outils' => $toolsCalled]);

        return new AgentResult(
            'Je n\'ai pas pu terminer l\'analyse dans le nombre d\'étapes autorisé. Pouvez-vous reformuler votre question de façon plus précise (une classe, une période…) ?',
            $toolsCalled,
            $usage,
            self::MAX_TURNS,
        );
    }

    /**
     * Outils envoyés au modèle : seulement ceux autorisés pour l'utilisateur.
     *
     * @return list<array<string, mixed>>
     */
    private function toolDefinitions(AgentContext $ctx): array
    {
        $definitions = [];
        foreach ($this->tools as $tool) {
            if ($this->isAllowed($tool, $ctx)) {
                $definitions[] = [
                    'name' => $tool->name(),
                    'description' => $tool->description(),
                    'input_schema' => $tool->inputSchema(),
                ];
            }
        }

        return $definitions;
    }

    private function isAllowed(AgentToolInterface $tool, AgentContext $ctx): bool
    {
        return $ctx->hasRole(self::REQUIRED_ROLE) && $ctx->hasAnyRole($tool->rolesAutorises());
    }

    /**
     * @param array<string, mixed> $block bloc tool_use
     *
     * @return array<string, mixed> bloc tool_result
     */
    private function runTool(array $block, AgentContext $ctx): array
    {
        $id = (string) ($block['id'] ?? '');
        $name = (string) ($block['name'] ?? '');
        $input = is_array($block['input'] ?? null) ? $block['input'] : [];

        // Nouvelle vérification des droits au moment de l'exécution : le modèle peut
        // demander un outil qui ne lui a pas été proposé.
        $tool = $this->tools[$name] ?? null;
        if ($tool === null || !$this->isAllowed($tool, $ctx)) {
            $this->logger->warning('Assistant IA : outil refusé', ['outil' => $name, 'utilisateur' => $ctx->user->getId()]);

            return $this->toolError($id, 'Cet outil n\'est pas disponible pour le profil de l\'utilisateur.');
        }

        try {
            $result = $tool->execute($input, $ctx);

            return [
                'type' => 'tool_result',
                'tool_use_id' => $id,
                'content' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ];
        } catch (InvalidToolInputException $e) {
            return $this->toolError($id, $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('Assistant IA : échec de l\'outil', ['outil' => $name, 'exception' => $e]);

            return $this->toolError($id, self::GENERIC_TOOL_ERROR);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toolError(string $id, string $message): array
    {
        return ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $message, 'is_error' => true];
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function callApi(array $payload, array $headers): array
    {
        $unavailable = 'L\'assistant est momentanément indisponible. Réessayez dans un instant.';

        for ($attempt = 1; ; ++$attempt) {
            try {
                $response = $this->httpClient->request('POST', self::API_URL, [
                    'headers' => $headers + [
                        'x-api-key' => (string) $this->apiKey,
                        'anthropic-version' => self::API_VERSION,
                        'content-type' => 'application/json',
                    ],
                    'json' => $payload,
                    'timeout' => 120,
                    'max_duration' => 180,
                ]);
                $status = $response->getStatusCode();
                $data = $response->toArray(false);
            } catch (TransportExceptionInterface|DecodingExceptionInterface $e) {
                $this->logger->error('Assistant IA : appel API impossible', ['exception' => $e]);
                throw new AssistantUnavailableException($unavailable, 0, $e);
            }

            if ($status < 400) {
                return $data;
            }

            // Surcharge ou erreur serveur : une seule nouvelle tentative.
            $retryable = $status === 429 || $status >= 500;
            if ($retryable && $attempt < 2) {
                usleep(1_000_000);
                continue;
            }

            $this->logger->error('Assistant IA : erreur API', [
                'status' => $status,
                'type' => $data['error']['type'] ?? null,
                'message' => $data['error']['message'] ?? null,
            ]);

            throw new AssistantUnavailableException($retryable
                ? 'L\'assistant est très sollicité en ce moment. Réessayez dans une minute.'
                : $unavailable);
        }
    }

    /**
     * @param list<mixed> $content
     */
    private function finalText(array $content, ?string $stopReason): string
    {
        if ($stopReason === 'refusal') {
            return 'Je ne peux pas répondre à cette demande.';
        }

        $parts = [];
        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $parts[] = $block['text'];
            }
        }
        $text = trim(implode("\n\n", $parts));

        if ($text === '') {
            return 'Je n\'ai pas de réponse à proposer. Pouvez-vous reformuler votre question ?';
        }
        if ($stopReason === 'max_tokens') {
            $text .= "\n\n(Réponse interrompue car trop longue.)";
        }

        return $text;
    }

    /**
     * Le décodage JSON transforme les objets vides en tableaux vides ; or l'« input »
     * d'un tool_use doit être renvoyé comme objet JSON.
     *
     * @param list<mixed> $content
     *
     * @return list<mixed>
     */
    private function normalizeContent(array $content): array
    {
        foreach ($content as $i => $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'tool_use' && ($block['input'] ?? []) === []) {
                $content[$i]['input'] = new \stdClass();
            }
        }

        return $content;
    }

    /**
     * @param array<string, int> $total
     * @param array<string, mixed> $usage
     */
    private function addUsage(array &$total, array $usage): void
    {
        foreach (['input_tokens', 'output_tokens', 'cache_creation_input_tokens', 'cache_read_input_tokens'] as $key) {
            if (is_int($usage[$key] ?? null)) {
                $total[$key] = ($total[$key] ?? 0) + $usage[$key];
            }
        }
    }
}
