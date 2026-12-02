<?php

namespace App\Controller;

use App\Assistant\AgentContext;
use App\Assistant\AgentContextFactory;
use App\Assistant\AgentService;
use App\Assistant\AssistantUnavailableException;
use App\Entity\AssistantLog;
use App\Entity\School;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Assistant IA conversationnel (lecture seule) du back-office.
 *
 * L'historique est conservé en session, par établissement, sous forme d'échanges
 * texte uniquement (question / réponse finale) : jamais de blocs tool_use /
 * tool_result, afin qu'une troncature ne sépare jamais un appel d'outil de son
 * résultat.
 */
#[Route('/assistant')]
#[IsGranted(AgentService::REQUIRED_ROLE)]
final class AssistantController extends AbstractController
{
    private const MAX_EXCHANGES = 10;
    private const MAX_QUESTION_LENGTH = 2000;
    private const CSRF_ID = 'assistant';

    public function __construct(
        private readonly AgentService $agent,
        private readonly AgentContextFactory $contextFactory,
        private readonly EntityManagerInterface $em,
        private readonly RateLimiterFactory $assistantLimiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/message', name: 'app_assistant_message', methods: ['POST'])]
    public function message(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['reponse' => 'Votre session a expiré. Rechargez la page.', 'erreur' => true], 403);
        }

        try {
            $payload = $request->toArray();
        } catch (\Throwable) {
            return $this->json(['reponse' => 'Requête invalide.', 'erreur' => true], 400);
        }

        $question = is_string($payload['question'] ?? null) ? trim($payload['question']) : '';
        if ($question === '') {
            return $this->json(['reponse' => 'Veuillez saisir une question.', 'erreur' => true], 400);
        }
        if (mb_strlen($question) > self::MAX_QUESTION_LENGTH) {
            return $this->json(['reponse' => sprintf('La question ne doit pas dépasser %d caractères.', self::MAX_QUESTION_LENGTH), 'erreur' => true], 400);
        }

        $ctx = $this->contextFactory->create();

        $limit = $this->assistantLimiter->create('user_' . $ctx->user->getId())->consume();
        if (!$limit->isAccepted()) {
            return $this->json([
                'reponse' => sprintf(
                    'Vous avez atteint la limite de questions. Réessayez après %s.',
                    $limit->getRetryAfter()->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('H\hi'),
                ),
                'erreur' => true,
            ], 429);
        }

        $session = $request->getSession();
        $key = $this->historyKey($ctx);
        $history = $this->readHistory($session, $key);

        // Libère le verrou de session pendant l'appel à l'API (plusieurs secondes),
        // pour ne pas bloquer la navigation dans les autres onglets.
        $session->save();

        $start = hrtime(true);
        try {
            $result = $this->agent->ask($question, $history, $ctx);
        } catch (AssistantUnavailableException $e) {
            $this->writeLog($ctx, $question, [], [], 0, 0, $start, false);

            return $this->json(['reponse' => $e->getMessage(), 'erreur' => true], 503);
        }

        $this->writeLog($ctx, $question, $result->toolsCalled, $result->usage, $result->inputTokens(), $result->outputTokens(), $start, true);

        $history[] = ['role' => 'user', 'content' => $question];
        $history[] = ['role' => 'assistant', 'content' => $result->answer];
        $session->set($key, array_slice($history, -2 * self::MAX_EXCHANGES));

        return $this->json(['reponse' => $result->answer]);
    }

    #[Route('/historique', name: 'app_assistant_history', methods: ['GET'])]
    public function history(Request $request): JsonResponse
    {
        $ctx = $this->contextFactory->create();

        return $this->json(['messages' => $this->readHistory($request->getSession(), $this->historyKey($ctx))]);
    }

    #[Route('/reinitialiser', name: 'app_assistant_reset', methods: ['POST'])]
    public function reset(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->headers->get('X-CSRF-Token'))) {
            return $this->json(['ok' => false], 403);
        }

        $ctx = $this->contextFactory->create();
        $request->getSession()->remove($this->historyKey($ctx));

        return $this->json(['ok' => true]);
    }

    /** Historique distinct par établissement : changer d'établissement ne mélange pas les données. */
    private function historyKey(AgentContext $ctx): string
    {
        return 'assistant_history_' . $ctx->school->getId();
    }

    /**
     * @return list<array{role: 'user'|'assistant', content: string}>
     */
    private function readHistory(SessionInterface $session, string $key): array
    {
        $history = [];
        foreach ((array) $session->get($key, []) as $message) {
            if (is_array($message)
                && in_array($message['role'] ?? null, ['user', 'assistant'], true)
                && is_string($message['content'] ?? null)) {
                $history[] = ['role' => $message['role'], 'content' => $message['content']];
            }
        }

        // Toujours commencer par une question et alterner question / réponse.
        if (count($history) % 2 === 1) {
            array_shift($history);
        }

        return $history;
    }

    /**
     * @param list<string>       $tools
     * @param array<string, int> $usage
     */
    private function writeLog(AgentContext $ctx, string $question, array $tools, array $usage, int $inputTokens, int $outputTokens, int $start, bool $success): void
    {
        try {
            $log = (new AssistantLog())
                ->setUser($this->em->getReference(User::class, $ctx->user->getId()))
                ->setSchool($this->em->getReference(School::class, $ctx->school->getId()))
                ->setQuestion($question)
                ->setToolsCalled($tools)
                ->setUsage($usage)
                ->setInputTokens($inputTokens)
                ->setOutputTokens($outputTokens)
                ->setDurationMs((int) ((hrtime(true) - $start) / 1_000_000))
                ->setSuccess($success);
            $this->em->persist($log);
            $this->em->flush();
        } catch (\Throwable $e) {
            // La journalisation ne doit jamais faire échouer la réponse à l'utilisateur.
            $this->logger->error('Assistant IA : journalisation impossible', ['exception' => $e]);
        }
    }
}
