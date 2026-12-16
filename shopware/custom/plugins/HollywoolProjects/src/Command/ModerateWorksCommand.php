<?php declare(strict_types=1);

namespace Hollywool\Projects\Command;

use Hollywool\Projects\Service\ProjectSnapshot;
use Hollywool\Projects\Service\ProjectStore;
use Hollywool\Projects\Service\WorksCacheInvalidator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Moderation queue for the first stage (the administration module comes later): list what is
 * waiting, approve, return with a reason, hide a published work or a comment, close a report.
 * The decision to publish stays with a person (owner decision Q10); nothing here runs on a timer.
 */
#[AsCommand(name: 'hollywool:works:moderate', description: 'List or decide on works waiting for review')]
class ModerateWorksCommand extends Command
{
    public function __construct(private readonly ProjectStore $store, private readonly WorksCacheInvalidator $cache)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, 'queue | reports | approve | return | hide | hide-comment | resolve-report');
        $this->addArgument('id', InputArgument::OPTIONAL, 'project, comment or report id (hex)');
        $this->addOption('note', null, InputOption::VALUE_REQUIRED, 'reason shown to the author (return, hide)', '');
        $this->addOption('indexable', null, InputOption::VALUE_NONE, 'approve: allow search engines (also needs the indexing flag)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string) $input->getArgument('action');
        $id = (string) $input->getArgument('id');
        $note = (string) $input->getOption('note');

        switch ($action) {
            case 'queue':
                foreach ($this->store->pendingQueue() as $row) {
                    $snapshot = json_decode((string) $row['pending_revision'], true) ?: [];
                    $output->writeln(\sprintf('%s | %s | by %s | photos %d | notes %d | %s', $row['id'], $row['title'], $snapshot['pseudonym'] ?? '?', \count($snapshot['photoIds'] ?? []), \count($snapshot['updates'] ?? []), ProjectSnapshot::readiness($snapshot) ?? 'ready'));
                }

                return self::SUCCESS;
            case 'reports':
                foreach ($this->store->openReports() as $r) {
                    $output->writeln(\sprintf('%s | work %s | comment %s | %s', $r['id'], $r['project_id'], $r['comment_id'] ?? '-', $r['reason']));
                }

                return self::SUCCESS;
        }

        if ($id === '') {
            $output->writeln('<error>id is required</error>');

            return self::INVALID;
        }

        // Tags before the change (a hide clears the revisions), flush after it.
        $tags = \in_array($action, ['approve', 'return', 'hide'], true) ? $this->cache->tagsFor($id) : [];
        $done = match ($action) {
            'approve' => $this->store->approve($id, (bool) $input->getOption('indexable')),
            'return' => $note !== '' && $this->store->returnToAuthor($id, $note),
            'hide' => $this->store->hide($id, $note),
            'hide-comment' => $this->store->hideComment($id),
            'resolve-report' => (function () use ($id): bool {
                $this->store->resolveReport($id);

                return true;
            })(),
            default => false,
        };
        if ($done && $action === 'approve') {
            $tags = array_values(array_unique([...$tags, ...$this->cache->tagsFor($id)]));
        }
        if ($done) {
            $this->cache->flush($tags);
        }
        $output->writeln($done ? 'done' : '<error>nothing changed (unknown id, wrong state, not ready, or a note is missing)</error>');

        return $done ? self::SUCCESS : self::FAILURE;
    }
}
