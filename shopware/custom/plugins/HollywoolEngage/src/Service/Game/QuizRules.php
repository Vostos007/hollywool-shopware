<?php declare(strict_types=1);

namespace Hollywool\Engage\Service\Game;

use Hollywool\Engage\Service\EngageConfig;
use Hollywool\Engage\Service\GameResult;
use Hollywool\Engage\Service\GameRules;

/**
 * Yarn, knitting and care quiz rules: the server selects and shuffles questions
 * from the locale question bank, keeps the answer key and the master tips in the
 * stored deal while hiding both from start() through DealFilter, and scores the
 * move journal on the server. A round runs on one of three difficulties over
 * five topics (fibers, needles, socks, care, brands); the difficulty comes from
 * the level option of start(), is clamped to the table and is fixed in the deal
 * together with the question time. The per question 50/50 hint and the answer
 * reveal are served through GameSessionService over the same stored deal: the
 * hint picks the two options to remove on the server, the reveal hands out the
 * correct index and the master tip only after the client has locked its answer.
 */
final class QuizRules implements GameRules, DealFilter, DealHints, DealReveal, ReadyCheck
{
    public const TOPICS = ['fibers', 'needles', 'socks', 'care', 'brands'];

    private const LEVELS = 3;

    // Combined question delivery and reveal transit, including one retry.
    private const NETWORK_ALLOWANCE_MS = 5500;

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
            'HintCoins' => 5,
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
        $hintCoins = min(10000, max(0, $config->gameInt($type, 'HintCoins', $salesChannelId)));

        return [
            'questionCount' => $questionCount,
            'questionMs' => $questionMs,
            'minAnswerMs' => $minAnswerMs,
            'fastMs' => $fastMs,
            'targetUnits' => $targetUnits,
            'minUnits' => $minUnits,
            'pointsBest' => $pointsBest,
            'hintCoins' => $hintCoins,
            'minSeconds' => 5,
        ];
    }

    public function deal(array $numbers, \Closure $random): array
    {
        $questionCount = (int) ($numbers['questionCount'] ?? 8);
        $questionMs = (int) ($numbers['questionMs'] ?? 15000);
        $difficulty = self::clampLevel($numbers['levelId'] ?? 1);
        $locale = \is_string($numbers['locale'] ?? null) ? $numbers['locale'] : 'en-GB';
        $bank = $this->loadBank($locale);
        $total = \count($bank);
        $pickCount = min($questionCount, $total);
        $bounded = static fn (int $min, int $max): int => max($min, min($max, (int) $random($min, $max)));

        $byTopic = array_fill_keys(self::TOPICS, []);
        foreach ($bank as $item) {
            $level = self::clampLevel($item['level'] ?? 1);
            if ($level !== $difficulty) {
                continue;
            }
            $topic = \in_array($item['topic'] ?? null, self::TOPICS, true) ? $item['topic'] : 'fibers';
            $byTopic[$topic][] = ['item' => $item, 'level' => $level, 'topic' => $topic];
        }

        $topicOrder = self::TOPICS;
        for ($i = \count($topicOrder) - 1; $i >= 1; $i--) {
            $swap = $bounded(0, $i);
            [$topicOrder[$i], $topicOrder[$swap]] = [$topicOrder[$swap], $topicOrder[$i]];
        }
        $cursors = array_fill_keys(self::TOPICS, 0);
        foreach ($byTopic as &$entries) {
            for ($k = \count($entries) - 1; $k >= 1; $k--) {
                $swap = $bounded(0, $k);
                [$entries[$k], $entries[$swap]] = [$entries[$swap], $entries[$k]];
            }
        }
        unset($entries);

        $picked = [];
        while (\count($picked) < $pickCount) {
            $added = false;
            foreach ($topicOrder as $topic) {
                if (\count($picked) >= $pickCount) {
                    break;
                }
                $entries = $byTopic[$topic];
                $cursor = $cursors[$topic];
                if ($cursor < \count($entries)) {
                    $picked[] = $entries[$cursor];
                    $cursors[$topic] = $cursor + 1;
                    $added = true;
                }
            }
            if (!$added) {
                break;
            }
        }

        $questions = [];
        foreach ($picked as $entry) {
            $item = $entry['item'];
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
            foreach ($indexed as $pos => $option) {
                $options[] = $option['text'];
                if ($option['ok']) {
                    $correct = $pos;
                }
            }
            $questions[] = [
                'id' => (string) $item['id'],
                'q' => (string) $item['q'],
                'topic' => $entry['topic'],
                'level' => $entry['level'],
                'options' => $options,
                'correct' => $correct,
                'tip' => \is_string($item['tip'] ?? null) ? $item['tip'] : null,
            ];
        }

        return [
            'durationMs' => \count($questions) * $questionMs + $questionMs,
            'questionMs' => $questionMs,
            'difficulty' => $difficulty,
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
            $questions[] = ($deal['questionClock'] ?? false)
                ? ['topic' => $question['topic']]
                : self::publicQuestion($question);
        }
        $deal['questions'] = $questions;
        unset($deal['reveals'], $deal['hints'], $deal['openedQuestion']);
        $numbers = \is_array($deal['numbers'] ?? null) ? $deal['numbers'] : null;
        if ($numbers !== null && \array_key_exists('hintCoins', $numbers)) {
            $deal['hintCoins'] = max(0, (int) $numbers['hintCoins']);
        }
        if (isset($numbers['minAnswerMs'])) {
            $deal['minAnswerMs'] = (int) $numbers['minAnswerMs'];
        }

        return $deal;
    }

    public static function publicQuestion(array $question): array
    {
        unset($question['correct'], $question['tip']);

        return $question;
    }

    public static function effectiveAnswerMs(int $answerMs, int $openedAt, int $revealedAt): int
    {
        return max($answerMs, $revealedAt - $openedAt - self::NETWORK_ALLOWANCE_MS);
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
        $timed = ($deal['questionClock'] ?? false) === true;
        $reveals = self::revealMap($deal, $timed);
        if ($reveals === null || ($reveals !== [] && max(array_keys($reveals)) >= \count($journal))) {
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
        $streak = 0;
        $bestStreak = 0;
        $prevTime = 0;
        $lastReveal = $reveals === [] ? -1 : max(array_keys($reveals));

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
            $effectiveMs = $dt;
            $reveal = $reveals[$index] ?? null;
            if ($reveal !== null) {
                if ($reveal[1] !== $answerIndex) {
                    return null;
                }
                if ($timed) {
                    [, , $openedAt, $revealedAt, $answerMs] = $reveal;
                    if ($answerMs !== $dt) {
                        return null;
                    }
                    $effectiveMs = self::effectiveAnswerMs($dt, $openedAt, $revealedAt);
                }
            } elseif ($timed || $index < $lastReveal) {
                // Both reveal attempts may have been lost. Only sealed answers score.
                $answerIndex = -1;
            }
            if (!$timed && $answerIndex !== -1 && $dt > $questionMs) {
                return null;
            }
            $prevTime = $t;
            if ($answerIndex !== -1) {
                $answered++;
            }
            $scored = $answerIndex === $question['correct'] && $dt >= $minAnswerMs && $effectiveMs <= $questionMs;
            $streak = $scored ? $streak + 1 : 0;
            $bestStreak = max($bestStreak, $streak);
            if ($scored) {
                $correct++;
                if ($effectiveMs < $fastMs) {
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
            'streak' => $bestStreak,
        ]);
    }

    public function hint(array $deal, int $questionIndex, \Closure $random): ?array
    {
        $questions = $deal['questions'] ?? null;
        if (!\is_array($questions) || !array_is_list($questions)) {
            return null;
        }
        $question = $questions[$questionIndex] ?? null;
        if (!\is_array($question) || !\is_int($question['correct'] ?? null)) {
            return null;
        }
        $options = \is_array($question['options'] ?? null) ? $question['options'] : [];
        if (\count($options) < 4) {
            return null;
        }
        $wrong = [];
        foreach (range(0, \count($options) - 1) as $index) {
            if ($index !== $question['correct']) {
                $wrong[] = $index;
            }
        }
        if (\count($wrong) < 2) {
            return null;
        }
        $bounded = static fn (int $min, int $max): int => max($min, min($max, (int) $random($min, $max)));
        for ($i = \count($wrong) - 1; $i >= 1; $i--) {
            $swap = $bounded(0, $i);
            [$wrong[$i], $wrong[$swap]] = [$wrong[$swap], $wrong[$i]];
        }

        return [$wrong[0], $wrong[1]];
    }

    public function reveal(array $deal, int $questionIndex): ?array
    {
        $questions = $deal['questions'] ?? null;
        if (!\is_array($questions) || !array_is_list($questions)) {
            return null;
        }
        $question = $questions[$questionIndex] ?? null;
        if (!\is_array($question) || !\is_int($question['correct'] ?? null)) {
            return null;
        }

        return [
            'correct' => $question['correct'],
            'tip' => \is_string($question['tip'] ?? null) ? $question['tip'] : null,
        ];
    }

    public function isReady(?string $locale = null): bool
    {
        $bank = $this->readBank($locale ?? 'en-GB');
        if ($bank === null) {
            return false;
        }
        $seen = [];
        foreach ($bank as $item) {
            $seen[self::clampLevel($item['level'] ?? 1)] = true;
        }
        for ($level = 1; $level <= self::LEVELS; $level++) {
            if (!isset($seen[$level])) {
                return false;
            }
        }

        return true;
    }

    private static function clampLevel(mixed $level): int
    {
        return \is_int($level) ? max(1, min(self::LEVELS, $level)) : 1;
    }

    /**
     * The reveal journal of a stored deal as a question index to answer map;
     * null when the recorded structure is broken.
     *
     * @param array<string, mixed> $deal
     *
     * @return array<int, list<int>>|null
     */
    private static function revealMap(array $deal, bool $timed): ?array
    {
        $raw = $deal['reveals'] ?? null;
        if ($raw === null) {
            return [];
        }
        if (!\is_array($raw) || !array_is_list($raw)) {
            return null;
        }
        $map = [];
        foreach ($raw as $pair) {
            if (!\is_array($pair) || !array_is_list($pair) || \count($pair) !== ($timed ? 5 : 2)) {
                return null;
            }
            [$question, $answer] = $pair;
            if (!\is_int($question) || !\is_int($answer) || $question < 0 || $answer < -1 || $answer > 3) {
                return null;
            }
            if ($timed && (!\is_int($pair[2]) || !\is_int($pair[3]) || !\is_int($pair[4]))) {
                return null;
            }
            $map[$question] = $pair;
        }

        return $map;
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
