<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\Console;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Console\Command\AbstractCommand;
use Kunena\Component\Importer\Administrator\Exporter\ExporterFactory;
use Kunena\Component\Importer\Administrator\Helper\ImportCheck;
use Kunena\Component\Importer\Administrator\Helper\ImporterState;
use Kunena\Component\Importer\Administrator\Helper\ImportRunner;
use Kunena\Component\Importer\Administrator\Model\ImportModel;
use Kunena\Forum\Libraries\Forum\KunenaForum;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The import from the console: no time limit of the web server, no page to keep open, and a stopped import continues
 * where it stopped. It shares its state with the pages of the importer: the forum, path and settings chosen there are
 * used, and what one imported the other sees.
 *
 *   php cli/joomla.php kunenaimporter:import --forum=phpbb3 --path=../phpBB3 --check
 *   php cli/joomla.php kunenaimporter:import
 *
 * @since  8.0.0
 */
final class ImportCommand extends AbstractCommand
{
    protected static $defaultName = 'kunenaimporter:import';

    protected function configure(): void
    {
        $this->setDescription('Import a forum into Kunena');
        $this->setHelp(<<<'HELP'
            Imports the forum chosen in Components > Kunena Importer, or the one of --forum, into Kunena.

            The options which are not imported yet are imported; a stopped import continues where it stopped.
            Users which match a Joomla user by their username or email only are left for the page Users of the importer.

              <info>php cli/joomla.php kunenaimporter:import --list</info>                  the forums
              <info>php cli/joomla.php kunenaimporter:import --forum=smf2 --path=../smf --check</info>
              <info>php cli/joomla.php kunenaimporter:import</info>                         import
              <info>php cli/joomla.php kunenaimporter:import --only=topics,messages --restart</info>
              <info>php cli/joomla.php kunenaimporter:import --report</info>
            HELP);

        $this->addOption('forum', null, InputOption::VALUE_REQUIRED, 'The forum to import (see --list); another forum starts from nothing');
        $this->addOption('path', null, InputOption::VALUE_REQUIRED, 'The folder of a standalone forum, relative to the folder of Joomla (as ../phpBB3)');
        $this->addOption('users', null, InputOption::VALUE_REQUIRED, 'joomla (map the users of the forum to the users of Joomla) or external (replace them)');
        $this->addOption('create-users', null, InputOption::VALUE_REQUIRED, 'yes: create a Joomla user for every user of the forum without one');
        $this->addOption('only', null, InputOption::VALUE_REQUIRED, 'Import only these options, separated by commas (see --report for their names)');
        $this->addOption('restart', null, InputOption::VALUE_NONE, 'Import the options from the start again, also the finished ones');
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Only check the forum, as the button Check: nothing is imported');
        $this->addOption('report', null, InputOption::VALUE_NONE, 'Only show what is imported and the report of the import');
        $this->addOption('list', null, InputOption::VALUE_NONE, 'Only list the forums which can be imported');
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $language = Factory::getApplication()->getLanguage();
        $language->load('com_kunenaimporter', JPATH_ADMINISTRATOR)
            || $language->load('com_kunenaimporter', JPATH_ADMINISTRATOR . '/components/com_kunenaimporter');

        if ($input->getOption('list')) {
            foreach (ExporterFactory::GROUPS as $group => $forums) {
                $io->section(Text::_('COM_KUNENAIMPORTER_GROUP_' . strtoupper($group)));
                $io->listing(array_map(static fn ($name) => $name . ' (' . Text::_('COM_KUNENAIMPORTER_FORUM_' . strtoupper($name)) . ')', array_keys($forums)));
            }

            return 0;
        }

        if (!class_exists(KunenaForum::class) || !KunenaForum::installed() || !KunenaForum::isCompatible('8.0')) {
            $io->error(Text::sprintf('COM_KUNENAIMPORTER_ERROR_KUNENA', '8.0'));

            return 1;
        }

        KunenaForum::setup();

        $state    = ImporterState::getInstance();
        $importer = new ImportModel();
        $forum    = (string) ($input->getOption('forum') ?? $state->getParam('extforum'));

        if (!ExporterFactory::exists($forum)) {
            $io->error(Text::_('COM_KUNENAIMPORTER_ERROR_NO_FORUM') . ' (--list)');

            return 1;
        }

        $state->chooseForum($forum, $importer->getImportOptions());
        $this->settings($input, $state);
        $state->save();

        $exporter = ExporterFactory::create($forum);
        $detected = $exporter->detect() && !$exporter->getError();

        $io->title(Text::sprintf('COM_KUNENAIMPORTER_TITLE_OPTIONS', $exporter->exttitle));
        $io->definitionList(...array_map(
            static fn ($message) => [(string) $message[0] => (string) $message[1] . ($message[2] === false ? ' ✗' : '')],
            $exporter->getMessages()
        ));
        $state->save();

        if (!$detected) {
            $io->error($exporter->getError() ?: Text::sprintf('COM_KUNENAIMPORTER_ERROR_NOT_DETECTED', $exporter->exttitle));

            return 1;
        }

        if ($input->getOption('check')) {
            return $this->check(new ImportCheck($exporter), $io);
        }

        $options = $exporter->getExportOptions($importer);

        if ($input->getOption('report')) {
            $this->report($io, $options, $importer);

            return 0;
        }

        $params = $this->selected($input, $options, $io);

        if ($params === null) {
            return 1;
        }

        if (!$params) {
            $io->success(Text::_('COM_KUNENAIMPORTER_CLI_NOTHING'));
            $this->report($io, $options, $importer);

            return 0;
        }

        $totals  = array_column($options, 'total', 'name');
        $current = '';
        $bar     = null;
        $runner  = new ImportRunner($exporter, $importer, static fn (): bool => false);

        @set_time_limit(0);

        try {
            $runner->import($params, function (string $option, int $done) use (&$current, &$bar, $io, $totals, $state): void {
                if ($option !== $current) {
                    $bar?->finish();
                    $current = $option;
                    $io->newLine();
                    $io->writeln(Text::_('COM_KUNENAIMPORTER_TASK_' . strtoupper($option)));
                    $bar = $io->createProgressBar(max(1, (int) ($totals[$option] ?? 0)));
                }

                $bar->setProgress(min($done, $bar->getMaxSteps()));

                // The progress is saved after each batch: a stopped import continues there.
                $state->save();
            });
            $bar?->finish();
        } catch (\RuntimeException $e) {
            $state->set('state', $params);
            $state->save();
            $io->newLine(2);
            $io->error(Text::sprintf('COM_KUNENAIMPORTER_ERROR_IMPORT', $e->getMessage()));

            return 1;
        }

        $state->set('state', $params);
        $state->save();
        $io->newLine(2);

        $this->report($io, $exporter->getExportOptions($importer), $importer);
        $io->success(Text::_('COM_KUNENAIMPORTER_IMPORT_DONE'));
        $io->note(Text::_('COM_KUNENAIMPORTER_CLI_RECOUNT'));

        return 0;
    }

    private function settings(InputInterface $input, ImporterState $state): void
    {
        if (($path = $input->getOption('path')) !== null) {
            $state->setParam('path', preg_replace('#[^A-Za-z0-9_\-./]#', '', (string) $path));
        }

        if (\in_array($input->getOption('users'), ['joomla', 'external'], true)) {
            $state->setParam('usermode', $input->getOption('users'));
        }

        if (\in_array($input->getOption('create-users'), ['yes', 'no'], true)) {
            $state->setParam('useradd', $input->getOption('create-users'));
        }
    }

    /**
     * The options to import: option => 1 to start it again, 0 to continue it (as the checkboxes of the page).
     *
     * @return  array<string, int>|null  Null for an unknown option.
     */
    private function selected(InputInterface $input, array $options, SymfonyStyle $io): ?array
    {
        $only    = array_filter(array_map('trim', explode(',', (string) $input->getOption('only'))));
        $names   = array_column($options, 'name');
        $unknown = array_diff($only, $names);

        if ($unknown) {
            $io->error(Text::sprintf('COM_KUNENAIMPORTER_CLI_UNKNOWN_OPTION', implode(', ', $unknown), implode(', ', $names)));

            return null;
        }

        $params = [];

        foreach ($options as $option) {
            if ($only && !\in_array($option['name'], $only, true)) {
                continue;
            }

            $done = $option['status'] >= $option['total'] && $option['status'] >= 0;

            if ($input->getOption('restart')) {
                $params[$option['name']] = 1;
            } elseif (!$done) {
                $params[$option['name']] = 0;
            }
        }

        return $params;
    }

    private function check(ImportCheck $check, SymfonyStyle $io): int
    {
        $styles = ['success' => 'info', 'info' => 'comment', 'warning' => 'comment', 'danger' => 'error'];

        foreach ($check->run() as $finding) {
            $style = $styles[$finding['level']] ?? 'info';
            $io->writeln("<{$style}>" . ($finding['level'] === 'warning' ? '! ' : '✓ ') . $finding['title'] . "</{$style}>");

            if ($finding['detail'] !== '') {
                $io->writeln('  ' . $finding['detail']);
            }

            foreach ($finding['items'] as $item) {
                $io->writeln('    - ' . $item);
            }
        }

        return 0;
    }

    private function report(SymfonyStyle $io, array $options, ImportModel $importer): void
    {
        $io->table(
            [Text::_('COM_KUNENAIMPORTER_HEADING_TASK'), 'name', Text::_('COM_KUNENAIMPORTER_HEADING_STATUS')],
            array_map(static fn ($o) => [Text::_($o['task']), $o['name'], $o['status'] < 0 ? '-' : $o['status'] . ' / ' . $o['total']], $options)
        );

        $report = $importer->getReport($options);

        if (!$report) {
            return;
        }

        $rows = [];

        foreach ($report as $row) {
            $notes = [];

            if ($row['failed']) {
                $notes[] = Text::sprintf('COM_KUNENAIMPORTER_REPORT_FAILED', $row['failed']) . ' ' . implode(' | ', $row['errors']);
            }

            if ($row['missing']) {
                $notes[] = Text::sprintf('COM_KUNENAIMPORTER_REPORT_MISSING_FILES', $row['missing']);
            }

            if (!empty($row['unmapped'])) {
                $notes[] = Text::sprintf('COM_KUNENAIMPORTER_REPORT_UNMAPPED', $row['unmapped']);
            }

            $rows[] = [Text::_($row['task']), $row['forum'], $row['kunena'] ?? '-', implode("\n", $notes)];
        }

        $io->section(Text::_('COM_KUNENAIMPORTER_REPORT_TITLE'));
        $io->table([Text::_('COM_KUNENAIMPORTER_HEADING_TASK'), Text::_('COM_KUNENAIMPORTER_REPORT_FORUM'),
            Text::_('COM_KUNENAIMPORTER_REPORT_KUNENA'), Text::_('COM_KUNENAIMPORTER_REPORT_NOTES')], $rows);
    }
}
