<?php declare(strict_types=1);

namespace Hollywool\Engage\Service;

/**
 * The fixed club task catalog: six types in a stable order, the points of each type
 * live in the plugin settings and 0 means the task is switched off. The code word
 * task shows up only while a word is configured. The manual tasks from the plan
 * setting follow the six types and carry their button, value and the manual mark.
 * Reward numbers exist here and in the admin settings only, never in code.
 */
class TaskCatalog
{
    /** The fixed order of the task types, the same everywhere the club shows them. */
    public const KEYS = ['order_paid', 'review', 'newsletter', 'birthday', 'daily_visit', 'codeword'];

    public function __construct(private readonly EngageConfig $config, private readonly ?ManualTaskPlan $manualTasks = null)
    {
    }

    /**
     * The visible catalog for one sales channel: every enabled task with its points,
     * in the fixed type order, then the manual tasks in their line order. The code
     * word needs a configured word on top of points. A manual entry also carries
     * button, value and manual true. Without an injected plan there are no manual
     * tasks.
     *
     * @return list<array{key: string, points: int, button?: string, value?: string, manual?: bool}>
     */
    public function all(string $salesChannelId): array
    {
        $all = [];
        foreach (self::KEYS as $key) {
            $points = $this->pointsOf($salesChannelId, $key);
            if ($points <= 0) {
                continue;
            }
            if ($key === 'codeword' && $this->config->tasksCodeWord($salesChannelId) === '') {
                continue;
            }
            $all[] = ['key' => $key, 'points' => $points];
        }
        foreach ($this->manualTasks?->tasks($salesChannelId) ?? [] as $task) {
            $all[] = [
                'key' => $task['key'],
                'points' => $task['points'],
                'button' => $task['button'],
                'value' => $task['value'],
                'manual' => true,
            ];
        }

        return $all;
    }

    /** Points of one task type; an unknown or switched off type answers 0. A manual task answers the points of its line. */
    public function pointsOf(string $salesChannelId, string $taskKey): int
    {
        $points = $this->config->tasksPoints($taskKey, $salesChannelId);
        if ($points > 0) {
            return $points;
        }
        foreach ($this->manualTasks?->tasks($salesChannelId) ?? [] as $task) {
            if ($task['key'] === $taskKey) {
                return $task['points'];
            }
        }

        return 0;
    }
}
