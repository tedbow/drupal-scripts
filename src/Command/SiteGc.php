<?php

namespace TedbowDrupalScripts\Command;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TedbowDrupalScripts\IssueRef;
use TedbowDrupalScripts\Settings;
use TedbowDrupalScripts\SiteMeta;
use TedbowDrupalScripts\Traits\GitLabTrait;
use TedbowDrupalScripts\Traits\SiteSetupTrait;

/**
 * Reports which dev sites under sites_dir are safe to delete.
 *
 * For every folder: resolve its issue(s) (.site-meta.json, a 7-digit number
 * in the folder name, the checked-out module branch), fetch each issue's
 * state, and look for work that exists nowhere else (dirty files, stashes,
 * commits on no remote). Never deletes unless --delete names a folder whose
 * verdict is `delete-safe`.
 */
class SiteGc extends CommandBase
{
    use GitLabTrait;
    use SiteSetupTrait;

    protected static $defaultName = 'site:gc';
    protected static $requireAtRoot = false;
    protected const REQUIRE_CLEAN_GIT = false;

    private const SKIP_DIRS = ['_templates', '_archive'];

    // drupal.org field_issue_status ids that mean the issue is done.
    private const DO_CLOSED = ['2', '3', '5', '6', '7', '17', '18'];

    private const DO_STATUS = [
        '1' => 'active',
        '2' => 'fixed',
        '3' => 'closed (duplicate)',
        '4' => 'postponed',
        '5' => "closed (won't fix)",
        '6' => 'closed (works as designed)',
        '7' => 'closed (fixed)',
        '8' => 'needs review',
        '13' => 'needs work',
        '14' => 'RTBC',
        '15' => 'patch (to be ported)',
        '16' => 'postponed (needs info)',
        '17' => 'closed (outdated)',
        '18' => 'closed (cannot reproduce)',
    ];

    protected function configure()
    {
        parent::configure();
        $this->setDescription('Report dev sites whose issue is closed and whether they hold local-only work');
        $this->addOption('only', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Limit to these folder names');
        $this->addOption('delete', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Delete these folders (only when verdict is delete-safe)');
        $this->addOption('no-size', null, InputOption::VALUE_NONE, 'Skip du (faster)');
        $this->addOption('all', null, InputOption::VALUE_NONE, 'Include folders with no resolvable issue in the report');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        if (self::FAILURE === parent::execute($input, $output)) {
            return self::FAILURE;
        }
        $format = $input->getOption('format');
        $progress = !in_array($format, ['json', 'md'], true) && $output->isDecorated();

        $sitesDir = $this->sitesDir();
        $only = $input->getOption('only');
        $deletes = $input->getOption('delete');
        if ($deletes && !$only) {
            $only = $deletes;
        }

        $folders = [];
        foreach (glob("$sitesDir/*", GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            if (in_array($name, self::SKIP_DIRS, true) || str_starts_with($name, '.')) {
                continue;
            }
            if ($only && !in_array($name, $only, true)) {
                continue;
            }
            $folders[] = $dir;
        }

        $rows = [];
        foreach ($folders as $dir) {
            if ($progress) {
                $output->write(sprintf("\r<comment>Scanning %s...</comment>\033[K", basename($dir)));
            }
            $row = $this->inspect($dir, !$input->getOption('no-size'));
            if (!$row['issues'] && !$input->getOption('all') && !$only) {
                continue;
            }
            $rows[] = $row;
        }
        if ($progress) {
            $output->write("\r\033[K");
        }

        usort($rows, fn ($a, $b) => [$a['verdict'], $b['size_kb']] <=> [$b['verdict'], $a['size_kb']]);

        if ($format === 'json') {
            $output->writeln(json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } elseif ($format === 'md') {
            $this->printMarkdown($rows, $output);
        } else {
            $this->printTable($rows);
        }

        return $deletes ? $this->delete($rows, $deletes) : self::SUCCESS;
    }

    // -----------------------------------------------------------------------
    // Inspection.
    // -----------------------------------------------------------------------

    private function inspect(string $dir, bool $withSize): array
    {
        $name = basename($dir);
        $meta = SiteMeta::read($dir);
        $repos = $this->findRepos($dir);
        $moduleRepo = $this->moduleRepo($repos);
        $projectPath = $this->gitLabProjectPath($meta, $moduleRepo);

        // Every issue this folder could belong to; all must be closed for the
        // folder to be safe (folder name and branch can disagree, e.g.
        // s3591873 holding a branch for #3591656).
        $candidates = $this->candidateIssues($name, $meta, $moduleRepo);
        $issues = [];
        foreach ($candidates as $number => $via) {
            $issues[] = ['number' => $number, 'via' => $via] + $this->lookupIssue($number, $projectPath);
        }

        $localOnly = 0;
        $stashes = 0;
        $dirty = [];
        $localBranches = [];
        foreach ($repos as $repo) {
            $label = $repo === $dir ? 'root' : basename($repo);
            $dirtyCount = $this->lineCount($this->capture('git status --porcelain', $repo));
            if ($dirtyCount) {
                $dirty[$label] = $dirtyCount;
            }
            $stashes += $this->lineCount($this->capture('git stash list', $repo));
            foreach (array_filter(explode("\n", $this->capture("git for-each-ref --format='%(refname:short)' refs/heads", $repo))) as $branch) {
                $count = (int) $this->capture(sprintf('git rev-list --count %s --not --remotes 2>/dev/null', escapeshellarg($branch)), $repo);
                if ($count > 0) {
                    $localOnly += $count;
                    $localBranches[] = "$label:$branch ($count)";
                }
            }
        }

        $ddev = is_file("$dir/.ddev/config.yaml")
            ? (preg_match('/^name:\s*(\S+)/m', (string) file_get_contents("$dir/.ddev/config.yaml"), $m) ? $m[1] : 'yes')
            : null;

        $states = array_column($issues, 'state');
        if (!$issues || in_array('unknown', $states, true)) {
            $verdict = 'unknown';
        } elseif (in_array('open', $states, true)) {
            $verdict = 'open';
        } else {
            $verdict = ($localOnly > 0 || $stashes > 0) ? 'closed-has-local-work' : 'delete-safe';
        }

        $sizeKb = $withSize ? (int) $this->capture(sprintf('du -sk %s | cut -f1', escapeshellarg($dir))) : 0;

        return [
            'folder'         => $name,
            'size'           => $withSize ? self::humanSize($sizeKb) : '',
            'size_kb'        => $sizeKb,
            'issues'         => $issues,
            'local_only'     => $localOnly,
            'local_branches' => $localBranches,
            'stashes'        => $stashes,
            'dirty'          => $dirty,
            'ddev'           => $ddev,
            'template'       => $meta['template'] ?? null,
            'verdict'        => $verdict,
        ];
    }

    /**
     * Git repos worth checking: the site root plus contrib/custom modules.
     *
     * @return string[]
     */
    private function findRepos(string $dir): array
    {
        $repos = [];
        if (is_dir("$dir/.git") || is_file("$dir/.git")) {
            $repos[] = $dir;
        }
        foreach (['modules/contrib', 'web/modules/contrib', 'modules/custom', 'web/modules/custom'] as $sub) {
            foreach (glob("$dir/$sub/*", GLOB_ONLYDIR) ?: [] as $module) {
                if (is_dir("$module/.git") || is_file("$module/.git")) {
                    $repos[] = $module;
                }
            }
        }
        return $repos;
    }

    private function moduleRepo(array $repos): ?string
    {
        foreach ($repos as $repo) {
            if (str_contains($repo, '/modules/')) {
                return $repo;
            }
        }
        return $repos[0] ?? null;
    }

    /**
     * The GitLab project ("project/canvas") this site's module comes from.
     */
    private function gitLabProjectPath(?array $meta, ?string $moduleRepo): ?string
    {
        if (!empty($meta['canonical_path'])) {
            return $meta['canonical_path'];
        }
        if ($moduleRepo) {
            $origin = $this->capture('git remote get-url origin 2>/dev/null', $moduleRepo);
            if (preg_match('~git\.drupal(?:code)?\.org[:/](project/[^/.]+)~', $origin, $m)) {
                return $m[1];
            }
        }
        return null;
    }

    /**
     * @return array<string, string> issue number => how it was found
     */
    private function candidateIssues(string $name, ?array $meta, ?string $moduleRepo): array
    {
        $issues = [];
        if (!empty($meta['issue_url'])) {
            try {
                $ref = IssueRef::parse($meta['issue_url']);
                if ($ref->number) {
                    $issues[$ref->number] = 'meta';
                }
            } catch (\InvalidArgumentException $e) {
                // Ignore unparsable meta.
            }
        }
        if (preg_match('/(?<![0-9])([0-9]{7})(?![0-9])/', $name, $m)) {
            $issues[$m[1]] ??= 'folder';
        }
        if ($moduleRepo) {
            $branch = $this->capture('git branch --show-current', $moduleRepo);
            if (preg_match('/^([0-9]{7})(?![0-9])/', $branch, $m)) {
                $issues[$m[1]] ??= 'branch';
            }
        }
        return $issues;
    }

    /**
     * Issue state. GitLab is authoritative when the module lives on
     * git.drupalcode.org (migrated queues keep stale d.o mirror nodes);
     * otherwise drupal.org, then the default GitLab project.
     */
    private function lookupIssue(string $issue, ?string $projectPath): array
    {
        if ($projectPath && ($gl = $this->lookupGitLab($issue, $projectPath))) {
            return $gl;
        }
        if ($do = $this->lookupDrupalOrg($issue)) {
            return $do;
        }
        $default = Settings::getSetting('default_gitlab_project', 'project/canvas');
        if ($default !== $projectPath && ($gl = $this->lookupGitLab($issue, $default))) {
            return $gl;
        }
        return ['state' => 'unknown', 'status' => '', 'closed_at' => null, 'title' => '', 'url' => null];
    }

    private function lookupGitLab(string $issue, string $projectPath): ?array
    {
        try {
            $gl = $this->getGitLabIssue('git.drupalcode.org', $projectPath, $issue);
        } catch (\Throwable $e) {
            return null;
        }
        if (!isset($gl['state'])) {
            return null;
        }
        return [
            'state'     => $gl['state'] === 'closed' ? 'closed' : 'open',
            'status'    => $gl['state'],
            'closed_at' => $gl['closed_at'] ?? null,
            'title'     => $gl['title'] ?? '',
            'url'       => $gl['web_url'] ?? "https://git.drupalcode.org/$projectPath/-/work_items/$issue",
        ];
    }

    private function lookupDrupalOrg(string $issue): ?array
    {
        try {
            $node = $this->getEntityInfo($issue);
        } catch (\Throwable $e) {
            return null;
        }
        if (($node->type ?? '') !== 'project_issue') {
            return null;
        }
        $status = (string) ($node->field_issue_status ?? '');
        $closed = in_array($status, self::DO_CLOSED, true);
        return [
            'state'     => $closed ? 'closed' : 'open',
            'status'    => self::DO_STATUS[$status] ?? $status,
            'closed_at' => $closed && isset($node->changed) ? date(DATE_ATOM, (int) $node->changed) : null,
            'title'     => $node->title ?? '',
            'url'       => "https://www.drupal.org/i/$issue",
        ];
    }

    private function lineCount(string $text): int
    {
        return $text === '' ? 0 : count(explode("\n", $text));
    }

    private static function humanSize(int $kb): string
    {
        if ($kb >= 1024 * 1024) {
            return sprintf('%.1fG', $kb / 1024 / 1024);
        }
        if ($kb >= 1024) {
            return sprintf('%dM', (int) round($kb / 1024));
        }
        return "{$kb}K";
    }

    // -----------------------------------------------------------------------
    // Output.
    // -----------------------------------------------------------------------

    private function tableRows(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $issueCells = [];
            $statusCells = [];
            $closedCells = [];
            foreach ($r['issues'] as $i) {
                $issueCells[] = '#' . $i['number'] . ($i['via'] === 'branch' ? ' (branch)' : '');
                $statusCells[] = $i['status'] ?: $i['state'];
                $closedCells[] = $i['closed_at'] ? substr($i['closed_at'], 0, 10) : '';
            }
            $notes = [];
            if ($r['local_only']) {
                $notes[] = "{$r['local_only']} local-only commits";
            }
            if ($r['stashes']) {
                $notes[] = "{$r['stashes']} stash(es)";
            }
            if ($r['dirty']) {
                $parts = [];
                foreach ($r['dirty'] as $repo => $n) {
                    $parts[] = "$repo:$n";
                }
                $notes[] = 'dirty ' . implode(' ', $parts);
            }
            if ($r['ddev']) {
                $notes[] = "ddev:{$r['ddev']}";
            }
            $out[] = [
                $r['folder'],
                $r['size'],
                implode("\n", $issueCells) ?: '-',
                implode("\n", $statusCells),
                implode("\n", $closedCells),
                implode(', ', $notes),
                $r['verdict'],
            ];
        }
        return $out;
    }

    private function printTable(array $rows): void
    {
        if (!$rows) {
            $this->style->warning('No issue-linked sites found.');
            return;
        }
        $this->style->table(['folder', 'size', 'issue', 'status', 'closed', 'local work', 'verdict'], $this->tableRows($rows));
        $safe = array_filter($rows, fn ($r) => $r['verdict'] === 'delete-safe');
        if ($safe) {
            $this->style->info('Delete the safe ones with: do.php site:gc --delete ' . implode(' --delete ', array_column($safe, 'folder')));
        }
    }

    private function printMarkdown(array $rows, OutputInterface $output): void
    {
        $output->writeln('| folder | size | issue | status | closed | local work | verdict |');
        $output->writeln('|---|---|---|---|---|---|---|');
        foreach ($this->tableRows($rows) as $cells) {
            $cells = array_map(fn ($c) => str_replace(["\n", '|'], ['<br>', '\|'], (string) $c), $cells);
            $output->writeln('| ' . implode(' | ', $cells) . ' |');
        }
    }

    // -----------------------------------------------------------------------
    // Deletion.
    // -----------------------------------------------------------------------

    private function delete(array $rows, array $names): int
    {
        $byName = array_column($rows, null, 'folder');
        $exit = self::SUCCESS;
        foreach ($names as $name) {
            $row = $byName[$name] ?? null;
            if (!$row) {
                $this->style->error("Not scanned: $name");
                $exit = self::FAILURE;
                continue;
            }
            if ($row['verdict'] !== 'delete-safe') {
                $this->style->error("Refusing to delete $name: verdict is {$row['verdict']}");
                $exit = self::FAILURE;
                continue;
            }
            $dir = $this->sitesDir() . '/' . $name;
            if (!$this->style->confirm("Delete $dir ({$row['size']})?", false)) {
                continue;
            }
            if ($row['ddev']) {
                $this->runLiveWarn(sprintf('ddev stop --unlist %s', escapeshellarg($row['ddev'])));
            }
            $this->removeSiteDir($dir);
            $this->style->success("Deleted $name");
        }
        return $exit;
    }
}
