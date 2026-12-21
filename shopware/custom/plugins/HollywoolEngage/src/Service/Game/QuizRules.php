<?php declare(strict_types=1);

namespace Hollywool\Engage\Service\Game;

use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\GameResult;
use Hollywool\Engage\Service\GameRules;

/**
 * Yarn, knitting and care quiz rules: the server selects and shuffles questions
 * from the locale question bank, keeps the answer key in the stored deal while
 * hiding it from start() through DealFilter, and scores the move journal on the
 * server.
 */
final class QuizRules implements GameRules, DealFilter, ReadyCheck
{
    private readonly string $quizDir;

    public function __construct(?string $quizDir = null)
    {
        $this->quizDir = $quizDir ?? dirname(__DIR__, 2) . '/Resources/quiz';
    }

    public function type(): string
    {
        return 'quiz';
    }

    public function page(): ?string
    {
        return 'quiz';
    }

    public function defaults(): array
    {
        return [
            'QuestionCount' => 8,
            'QuestionMs' => 15000,
            'MinAnswerMs' => 2000,
            'FastMs' => 5000,
            'TargetUnits' => 16,
            'MinUnits' => 4,
            'PointsBest' => 0,
        ];
    }

    public function numbers(EngageConfig $config, ?string $salesChannelId): array
    {
        $type = $this->type();
        $questionCount = min(30, max(3, $config->gameInt($type, 'QuestionCount', $salesChannelId)));
        $questionMs = min(60000, max(5000, $config->gameInt($type, 'QuestionMs', $salesChannelId)));
        $minAnswerMax = max(500, $questionMs - 500);
        $minAnswerMs = min($minAnswerMax, max(500, $config->gameInt($type, 'MinAnswerMs', $salesChannelId)));
        $fastMs = min($questionMs, max($minAnswerMs, $config->gameInt($type, 'FastMs', $salesChannelId)));
        $targetUnits = min(100, max(1, $config->gameInt($type, 'TargetUnits', $salesChannelId)));
        $minUnits = min($targetUnits, max(0, $config->gameInt($type, 'MinUnits', $salesChannelId)));
        $pointsBest = max(0, $config->gameInt($type, 'PointsBest', $salesChannelId));

        return [
            'questionCount' => $questionCount,
            'questionMs' => $questionMs,
            'minAnswerMs' => $minAnswerMs,
            'fastMs' => $fastMs,
            'targetUnits' => $targetUnits,
            'minUnits' => $minUnits,
            'pointsBest' => $pointsBest,
            'minSeconds' => 5,
        ];
    }

    public function deal(array $numbers, \Closure $random): array
    {
        $questionCount = (int) ($numbers['questionCount'] ?? 8);
        $questionMs = (int) ($numbers['questionMs'] ?? 15000);
        $locale = \is_string($numbers['locale'] ?? null) ? $numbers['locale'] : 'en-GB';
        $bank = $this->loadBank($locale);
        $total = \count($bank);
        $pickCount = min($questionCount, $total);
        $bounded = static fn (int $min, int $max): int => max($min, min($max, (int) $random($min, $max)));

        // Partial Fisher-Yates draws $pickCount unique questions without replacement.
        for ($i = 0; $i < $pickCount; $i++) {
            $j = $bounded($i, $total - 1);
            [$bank[$i], $bank[$j]] = [$bank[$j], $bank[$i]];
        }

        $questions = [];
        for ($i = 0; $i < $pickCount; $i++) {
            $item = $bank[$i];
            $indexed = [];
            foreach ($item['a'] as $pos => $text) {
                $indexed[] = ['text' => (string) $text, 'ok' => $pos === 0];
            }
            for ($k = \count($indexed) - 1; $k >= 1; $k--) {
                $swap = $bounded(0, $k);
                [$indexed[$k], $indexed[$swap]] = [$indexed[$swap], $indexed[$k]];
            }
            $options = [];
            $correct = 0;
            foreach ($indexed as $pos => $entry) {
                $options[] = $entry['text'];
                if ($entry['ok']) {
                    $correct = $pos;
                }
            }
            $questions[] = [
                'id' => (string) $item['id'],
                'q' => (string) $item['q'],
                'options' => $options,
                'correct' => $correct,
            ];
        }

        return [
            'durationMs' => $pickCount * $questionMs + $questionMs,
            'questionMs' => $questionMs,
            'questions' => $questions,
        ];
    }

    public function publicDeal(array $deal): array
    {
        $questions = [];
        foreach (\is_array($deal['questions'] ?? null) ? $deal['questions'] : [] as $question) {
            if (!\is_array($question)) {
                continue;
            }
            unset($question['correct']);
            $questions[] = $question;
        }
        $deal['questions'] = $questions;

        return $deal;
    }

    public function judge(array $deal, array $journal, int $elapsedMs, array $numbers): ?GameResult
    {
        $questions = $deal['questions'] ?? null;
        if (!\is_array($questions) || !array_is_list($questions)) {
            return null;
        }
        if (!array_is_list($journal)) {
            return null;
        }
        $effectiveCount = \count($questions);
        if (\count($journal) > $effectiveCount) {
            return null;
        }

        $questionMs = \is_int($deal['questionMs'] ?? null) && $deal['questionMs'] > 0
            ? $deal['questionMs']
            : max(1, (int) ($numbers['questionMs'] ?? 15000));
        $minAnswerMs = (int) ($numbers['minAnswerMs'] ?? 2000);
        $fastMs = (int) ($numbers['fastMs'] ?? 5000);
        $targetUnits = max(1, (int) ($numbers['targetUnits'] ?? 16));
        $minUnits = (int) ($numbers['minUnits'] ?? 4);
        $pointsBest = max(0, (int) ($numbers['pointsBest'] ?? 0));

        $answered = 0;
        $correct = 0;
        $fast = 0;
        $units = 0;
        $prevTime = 0;

        foreach ($journal as $index => $move) {
            if (!\is_array($move) || !array_is_list($move) || \count($move) !== 2) {
                return null;
            }
            $answerIndex = $move[0];
            $t = $move[1];
            if (!\is_int($answerIndex) || !\is_int($t) || $answerIndex < -1 || $answerIndex > 3) {
                return null;
            }
            if ($t < $prevTime) {
                return null;
            }
            $question = $questions[$index] ?? null;
            if (!\is_array($question) || !\is_int($question['correct'] ?? null)) {
                return null;
            }

            $dt = $t - $prevTime;
            if ($answerIndex !== -1 && $dt > $questionMs) {
                return null;
            }
            $prevTime = $t;
            if ($answerIndex !== -1) {
                $answered++;
            }
            if ($answerIndex === $question['correct'] && $dt >= $minAnswerMs) {
                $correct++;
                if ($dt < $fastMs) {
                    $fast++;
                    $units += 2;
                } else {
                    $units += 1;
                }
            }
        }

        if ($pointsBest <= 0 || $units < $minUnits) {
            $points = 0;
        } elseif ($units >= $targetUnits) {
            $points = $pointsBest;
        } else {
            $points = intdiv($pointsBest, $targetUnits) * $units
                + intdiv(2 * ($pointsBest % $targetUnits) * $units + $targetUnits, 2 * $targetUnits);
        }

        return new GameResult($points, \count($journal), [
            'answered' => $answered,
            'correct' => $correct,
            'fast' => $fast,
            'units' => $units,
        ]);
    }

    public function isReady(?string $locale = null): bool
    {
        return $this->readBank($locale ?? 'en-GB') !== null;
    }

    /**
     * @return list<array{id: string, q: string, a: list<string>}>
     */
    private function loadBank(string $locale): array
    {
        $bank = $this->readBank($locale, true);
        if ($bank === null) {
            throw new \RuntimeException('quiz question bank missing');
        }

        return $bank;
    }

    /**
     * @return list<array{id: string, q: string, a: list<string>}>|null
     */
    private function readBank(string $locale, bool $throwOnError = false): ?array
    {
        $trimmed = trim($locale);
        $path = null;
        if ($trimmed !== '' && preg_match('/^[A-Za-z0-9-]+$/', $trimmed) === 1) {
            $want = strtolower($trimmed) . '.json';
            foreach (@scandir($this->quizDir) ?: [] as $entry) {
                if (strtolower($entry) === $want && is_file($this->quizDir . '/' . $entry)) {
                    $path = $this->quizDir . '/' . $entry;
                    break;
                }
            }
        }
        if ($path === null) {
            $path = $this->quizDir . '/en-GB.json';
        }
        if (!is_file($path)) {
            if ($throwOnError) {
                throw new \RuntimeException('quiz question bank missing: ' . $path);
            }

            return null;
        }
        $raw = @file_get_contents($path);
        if (!\is_string($raw)) {
            if ($throwOnError) {
                throw new \RuntimeException('quiz question bank missing: ' . $path);
            }

            return null;
        }
        $decoded = json_decode($raw, true);
        if (!\is_array($decoded) || !array_is_list($decoded) || $decoded === []) {
            if ($throwOnError) {
                throw new \RuntimeException('quiz question bank invalid: ' . $path);
            }

            return null;
        }

        $unique = [];
        $seen = [];
        foreach ($decoded as $item) {
            if (!\is_array($item) || !\is_string($item['id'] ?? null)) {
                continue;
            }
            $id = $item['id'];
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $unique[] = $item;
        }
        if ($unique === []) {
            if ($throwOnError) {
                throw new \RuntimeException('quiz question bank invalid: ' . $path);
            }

            return null;
        }

        return $unique;
    }
}
