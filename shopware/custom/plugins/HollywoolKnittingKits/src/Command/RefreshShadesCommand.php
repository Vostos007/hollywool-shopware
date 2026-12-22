<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Command;

use Hollywool\KnittingKits\Kit\KitShadeRefresher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Appends newly published yarn shades to kit recipes (published and drafts). Dry-run
 * by default: shows what would be appended; pass --apply to write. Never removes or
 * deactivates existing options; only parent-sourced yarn roles are refreshed. When the
 * saved skein count differs from the compiled source, the whole role is left alone. A
 * source yarn that has no saved shade in the role is skipped on its own; the other yarns
 * of the role are still refreshed. Both cases are counted as role_source_mismatch in the
 * stats line and logged, so the counter explains a quiet run.
 */
#[AsCommand(
    name: 'hollywool:kit:refresh-shades',
    description: 'Dry-run or append new yarn shade variants to kit recipe role options',
)]
final class RefreshShadesCommand extends Command
{
    public function __construct(private readonly KitShadeRefresher $refresher)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Append the missing shade options (dry-run by default)')
            ->addOption('pattern-key', null, InputOption::VALUE_REQUIRED, 'Restrict the refresh to one pattern key (slug)')
            ->addOption(
                'verify-colours',
                null,
                InputOption::VALUE_REQUIRED,
                'Read-only: re-measure up to N shades that already carry a measured value and report the distance (implies no --apply)',
            )
            ->addOption('json', null, InputOption::VALUE_NONE, 'Machine-readable JSON report');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $apply = (bool) $input->getOption('apply');
        $patternKey = $input->getOption('pattern-key');

        // Read-only re-measurement of shades that already carry a value: it never
        // combines with --apply, which writes.
        $verify = $input->getOption('verify-colours');
        if ($verify !== null) {
            if (!\is_string($verify) || !preg_match('/^[0-9]+\z/', $verify) || (int) $verify < 1) {
                $output->writeln('<error>invalid_verify_colours</error>');

                return Command::INVALID;
            }
            if ($apply) {
                $output->writeln('<error>verify_colours_is_read_only</error>');

                return Command::INVALID;
            }
            $result = $this->refresher->verifyColours((int) $verify);
            $output->writeln(
                (string) json_encode($result, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
                OutputInterface::OUTPUT_RAW,
            );

            return Command::SUCCESS;
        }

        // An option given but empty must not widen --apply to every recipe; \z, not $, so a
        // trailing newline is refused too.
        if ($patternKey !== null && (!\is_string($patternKey) || !preg_match('/^[a-z0-9][a-z0-9\-]{0,63}\z/', $patternKey))) {
            $output->writeln('<error>invalid_pattern_key</error>');

            return Command::INVALID;
        }

        $result = $this->refresher->refresh($apply, $patternKey);

        if ((bool) $input->getOption('json')) {
            $json = json_encode(
                ['apply' => $apply, 'patternKey' => $patternKey, ...$result],
                \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE,
            ) ?: '{}';
            $output->writeln($json, OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        }

        foreach ($result['items'] as $item) {
            $output->writeln(sprintf(
                '%s (%s) role %s: %s %s',
                (string) $item['recipe_key'],
                (string) $item['pattern_key'],
                (string) $item['role'],
                $apply ? 'added' : 'would add',
                implode(',', $item['added']),
            ));
            if (($item['no_colour'] ?? []) !== []) {
                $output->writeln(sprintf('  held, no try-on colour yet: %s', implode(',', $item['no_colour'])));
            }
        }
        foreach ($result['errors'] as $error) {
            $output->writeln(sprintf(
                '<comment>warning: %s: %s</comment>',
                (string) $error['recipe_key'],
                (string) $error['error'],
            ));
        }
        $stats = $result['stats'] ?? [];
        $output->writeln(implode(' ', array_map(
            static fn (string $k, int $v): string => $k . '=' . $v,
            array_keys($stats),
            array_values($stats),
        )));
        $output->writeln($apply ? 'kit shade refresh applied' : 'kit shade refresh dry-run (pass --apply to write)');

        return Command::SUCCESS;
    }
}
