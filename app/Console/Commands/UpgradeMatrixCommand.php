<?php

namespace App\Console\Commands;

use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\SourceNameRegistry;
use App\Upgrade\SourceParents;
use App\Upgrade\StepRegistry;
use App\Upgrade\Steps\FileUpgrade;
use Illuminate\Console\Command;

class UpgradeMatrixCommand extends Command
{
    protected $signature = 'openpne:upgrade-matrix';

    protected $description = 'Render the OpenPNE 3 → 4 upgrade mapping matrix as Markdown';

    public function handle(): int
    {
        // Resolve SourceRef tokens to bare table names so the human matrix never shows the
        // {{src:…}} placeholders the steps carry for prefix/database qualification.
        $compiler = new InsertSelectCompiler;

        foreach (StepRegistry::all() as $step) {
            $this->line("## `{$step->sourceTable()}` → `{$step->targetTable()}`");
            $this->line('');
            $this->line('| target column | source / expression |');
            $this->line('|---|---|');

            foreach ($step->columns() as $target => $column) {
                $from = $column->source ?? '`'.str_replace("\n", ' ', $compiler->resolveSourceRefs((string) $column->expr)).'`';
                $this->line("| `{$target}` | {$from} |");
            }

            if ($step->filter() !== null) {
                // Without this the matrix reads as a full-table copy; the filter is what
                // splits one source table across several targets.
                $this->line('');
                $this->line('Filter: `'.$compiler->resolveSourceRefs($step->filter()).'`');
            }

            foreach (SourceParents::OF[$step->sourceTable()] ?? [] as $column => $parent) {
                $this->line('');
                $this->line("Left behind: a row whose `{$column}` names no `{$parent}` row.");
            }

            if ($step->pendingTargets() !== []) {
                $this->line('');
                $this->line('Pending targets:');
                foreach ($step->pendingTargets() as $name => $reason) {
                    $this->line("- `{$name}` — {$reason}");
                }
            }

            if ($step->gaps() !== []) {
                $this->line('');
                $this->line('Accepted gaps:');
                foreach ($step->gaps() as $name => $reason) {
                    $this->line("- `{$name}` — {$reason}");
                }
            }

            $this->line('');
        }

        if (StepRegistry::unsteppedSourceTables() !== []) {
            $this->line('## Source tables without a standalone step');
            $this->line('');
            $this->line('Dispositions for OpenPNE 3 source tables the upgrade accounts for without a standalone step — flattened into another table via subquery, handled by the runner outside the step pipeline, or deliberately not carried:');
            foreach (StepRegistry::unsteppedSourceTables() as $table => $reason) {
                $this->line("- `{$table}` — {$reason}");
            }
            $this->line('');
        }

        if (StepRegistry::unownedFileColumns() !== []) {
            $this->line('## Migrated columns whose file is left ownerless');
            $this->line('');
            $this->line('file_id columns on migrated tables whose file FileUpgrade leaves ownerless (the binary and the link are kept):');
            foreach (StepRegistry::unownedFileColumns() as $column => $reason) {
                $this->line("- `{$column}` — {$reason}");
            }
            $this->line('');
        }

        $this->line('## `file` rows owned through their name');
        $this->line('');
        $this->line('opUploadFilePlugin files carry their owner only in the name; a file no referencing table claims is owned by:');
        foreach ((new FileUpgrade)->namePrefixOwners() as $alias => $spec) {
            $this->line("- `/{$spec['prefix']}{id}/…` — `{$alias}` {id}, when `{$spec['table']}` holds that id".($spec['guard'] === null ? '' : ' and the upgrade carries it'));
        }
        $this->line('');

        // member_config is a KV table; the per-step column audit cannot show which names are
        // migrated vs dropped, so list that per-name coverage explicitly.
        $this->line('## `member_config` name coverage');
        $this->line('');
        $this->line('Per-name disposition of OpenPNE 3 `member_config`. A name not listed is an unrecognised custom config the upgrade does not migrate.');
        foreach (StepRegistry::memberConfigDispositions() as $name => $disposition) {
            $this->line("- `{$name}` — {$disposition}");
        }
        $this->registered('member_config');
        $this->line('');

        // community_config is the same shape: a KV table read by subquery, so its per-name coverage
        // is listed rather than derived from a step.
        $this->line('## `community_config` name coverage');
        $this->line('');
        $this->line('Per-name disposition of OpenPNE 3 `community_config`. A name not listed is an unrecognised custom config the upgrade does not migrate.');
        foreach (StepRegistry::communityConfigDispositions() as $name => $disposition) {
            $this->line("- `{$name}` — {$disposition}");
        }
        $this->registered('community_config');
        $this->line('');

        // notification_mail is stepped, but its name filter only carries the templates OpenPNE 4 sends;
        // list why each other name is dropped so an excluded template is not an invisible omission.
        $this->line('## `notification_mail` name coverage');
        $this->line('');
        $this->line('Per-name disposition of OpenPNE 3 `notification_mail`. Names not in the filter are dropped, with the reason here.');
        foreach (StepRegistry::notificationMailDispositions() as $name => $disposition) {
            $this->line("- `{$name}` — {$disposition}");
        }
        $this->registered('notification_mail');
        $this->line('');

        $this->line('## `sns_config` name coverage');
        $this->line('');
        $this->line('Per-name disposition of OpenPNE 3 `sns_config`. A name not listed is an unrecognised custom setting the upgrade does not migrate.');
        foreach (StepRegistry::snsConfigDispositions() as $name => $disposition) {
            $this->line("- `{$name}` — {$disposition}");
        }
        $this->registered('sns_config');
        $this->line('');

        return self::SUCCESS;
    }

    private function registered(string $table): void
    {
        foreach (app(SourceNameRegistry::class)->dispositions($table) as $name => $disposition) {
            $this->line("- `{$name}` — Registered by an installed package: {$disposition}");
        }
    }
}
