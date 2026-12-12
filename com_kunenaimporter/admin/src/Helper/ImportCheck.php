<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Kunena\Component\Importer\Administrator\Exporter\Exporter;

/**
 * Looks at the forum before the import, without writing anything: what the import replaces, which users meet a user of
 * Joomla, which files of attachments are missing, which categories have an access which Joomla does not have, and which
 * markup of the messages Kunena would not show. A large forum is checked in part: the samples are said.
 *
 * @since  8.0.0
 */
final class ImportCheck
{
    /** The users, attachments and messages read at most by one check (a check stays one request). */
    private const int SAMPLE = 5000;

    /** The rows of the forum read at a time. */
    private const int BATCH = 500;

    /** The names shown at most in one finding. */
    private const int SHOWN = 8;

    /** The BBCode tags which Kunena 8 knows. */
    private const array TAGS = ['*', 'acronym', 'allow', 'article', 'attachment', 'b', 'br', 'center', 'code', 'color',
        'columns', 'confidential', 'dailymotion', 'default', 'ebay', 'email', 'file', 'font', 'hide', 'hidetext',
        'highlight', 'hr', 'i', 'img', 'indent', 'instagram', 'left', 'li', 'list', 'map', 'mention', 'myspace', 'nextcol',
        'ol', 'pre', 'private', 'quote', 'right', 'rtl', 'rule', 's', 'size', 'soundcloud', 'spoiler', 'strike', 'sub',
        'sup', 'table', 'tableau', 'td', 'terminal', 'th', 'tr', 'tweet', 'u', 'ul', 'url', 'video', 'vimeo', 'youtube'];

    private DatabaseInterface $db;

    /** @var array<int, array{level: string, title: string, detail: string, items: string[]}> */
    private array $findings = [];

    public function __construct(private readonly Exporter $exporter)
    {
        $this->db = Factory::getContainer()->get(DatabaseInterface::class);
    }

    /**
     * @return  array<int, array{level: string, title: string, detail: string, items: string[]}>
     */
    public function run(): array
    {
        $this->kunena();

        if ($this->exporter->external && $this->exporter->countData('users') !== false) {
            $this->users();
        }

        if ($this->exporter->countData('categories') !== false) {
            $this->categories();
        }

        if ($this->exporter->countData('attachments') !== false) {
            $this->attachments();
        }

        if ($this->exporter->countData('messages') !== false) {
            $this->messages();
        }

        return $this->findings;
    }

    /**
     * @param   string    $level  success, info, warning or danger (the colours of Bootstrap)
     * @param   string[]  $items
     */
    private function add(string $level, string $title, string $detail = '', array $items = []): void
    {
        $this->findings[] = ['level' => $level, 'title' => $title, 'detail' => $detail, 'items' => \array_slice($items, 0, self::SHOWN)];
    }

    /**
     * The rows of an option of the forum, a batch at a time, until the sample is read.
     */
    private function rows(string $option): \Generator
    {
        $start   = 0;
        $lastkey = 0;

        while ($start < self::SAMPLE) {
            $data = $this->exporter->exportData($option, $start, self::BATCH, $lastkey);

            if (!$data) {
                return;
            }

            foreach ($data as $row) {
                yield $row;
            }

            $start  += \count($data);
            end($data);
            $lastkey = key($data);

            if (\count($data) < self::BATCH) {
                return;
            }
        }
    }

    private function sample(string $option, int $read): string
    {
        $total = (int) $this->exporter->countData($option);

        return $read < $total ? Text::sprintf('COM_KUNENAIMPORTER_CHECK_SAMPLE', $read, $total) : '';
    }

    private function kunena(): void
    {
        $counts = [];

        foreach (['categories' => '#__kunena_categories', 'topics' => '#__kunena_topics', 'messages' => '#__kunena_messages'] as $name => $table) {
            $counts[$name] = (int) $this->db->setQuery('SELECT COUNT(*) FROM ' . $this->db->quoteName($table))->loadResult();
        }

        if (array_sum($counts)) {
            $this->add('warning', Text::_('COM_KUNENAIMPORTER_CHECK_KUNENA_NOT_EMPTY'),
                Text::sprintf('COM_KUNENAIMPORTER_CHECK_KUNENA_NOT_EMPTY_DESC', $counts['categories'], $counts['topics'], $counts['messages']));
        } else {
            $this->add('success', Text::_('COM_KUNENAIMPORTER_CHECK_KUNENA_EMPTY'));
        }
    }

    /**
     * The users of the forum against the users of Joomla: the same username and email is the same person (mapped by
     * itself); only one of them is for the administrator to decide; two users of the forum with one email cannot both
     * become a Joomla user.
     */
    private function users(): void
    {
        $byEmail = [];
        $read    = 0;
        $batch   = [];
        $auto    = [];
        $choose  = [];

        $flush = function () use (&$batch, &$auto, &$choose): void {
            if (!$batch) {
                return;
            }

            $names  = array_map(fn ($u) => $this->db->quote(mb_strtolower($u['username'])), $batch);
            $emails = array_map(fn ($u) => $this->db->quote(mb_strtolower($u['email'])), $batch);
            $query  = 'SELECT LOWER(username) AS username, LOWER(email) AS email FROM #__users WHERE LOWER(username) IN ('
                . implode(',', $names) . ') OR LOWER(email) IN (' . implode(',', $emails) . ')';
            $users  = $this->db->setQuery($query)->loadObjectList();
            $names  = array_column($users, 'email', 'username');
            $emails = array_column($users, 'username', 'email');

            foreach ($batch as $user) {
                $name  = mb_strtolower($user['username']);
                $email = mb_strtolower($user['email']);

                if ($name !== '' && isset($names[$name]) && $names[$name] === $email) {
                    $auto[] = $user['username'];
                } elseif (($name !== '' && isset($names[$name])) || ($email !== '' && isset($emails[$email]))) {
                    $choose[] = $user['username'];
                }
            }

            $batch = [];
        };

        foreach ($this->rows('users') as $row) {
            $read++;
            $user = ['username' => (string) ($row->username ?? ''), 'email' => (string) ($row->email ?? '')];

            if ($user['email'] !== '') {
                $byEmail[mb_strtolower($user['email'])][] = $user['username'];
            }

            $batch[] = $user;

            if (\count($batch) >= self::BATCH) {
                $flush();
            }
        }

        $flush();

        $sample = $this->sample('users', $read);
        $shared = array_filter($byEmail, static fn ($names) => \count($names) > 1);

        if ($shared) {
            $this->add('warning', Text::sprintf('COM_KUNENAIMPORTER_CHECK_USERS_SHARED_EMAIL', \count($shared)),
                trim(Text::_('COM_KUNENAIMPORTER_CHECK_USERS_SHARED_EMAIL_DESC') . ' ' . $sample),
                array_map(static fn ($names) => implode(', ', $names), array_values($shared)));
        }

        if ($choose) {
            $this->add('warning', Text::sprintf('COM_KUNENAIMPORTER_CHECK_USERS_CHOOSE', \count($choose)),
                trim(Text::_('COM_KUNENAIMPORTER_CHECK_USERS_CHOOSE_DESC') . ' ' . $sample), $choose);
        }

        if ($auto) {
            $this->add('info', Text::sprintf('COM_KUNENAIMPORTER_CHECK_USERS_AUTO', \count($auto)),
                trim(Text::_('COM_KUNENAIMPORTER_CHECK_USERS_AUTO_DESC') . ' ' . $sample), $auto);
        }

        if (!$shared && !$choose && !$auto) {
            $this->add('success', Text::sprintf('COM_KUNENAIMPORTER_CHECK_USERS_NEW', $read), $sample);
        }
    }

    /**
     * The access of the categories: a group or viewing level of Joomla which the site does not have hides the category.
     */
    private function categories(): void
    {
        $groups = array_map('intval', $this->db->setQuery('SELECT id FROM #__usergroups')->loadColumn());
        $levels = array_map('intval', $this->db->setQuery('SELECT id FROM #__viewlevels')->loadColumn());
        $bad    = [];

        foreach ($this->rows('categories') as $row) {
            $type = (string) ($row->accesstype ?? 'joomla.level');

            if ($type === 'joomla.level' && isset($row->access) && !\in_array((int) $row->access, $levels, true)) {
                $bad[] = Text::sprintf('COM_KUNENAIMPORTER_CHECK_CATEGORY_LEVEL', $row->name ?? $row->id, (int) $row->access);
            }

            if ($type === 'joomla.group') {
                foreach (['pub_access', 'admin_access'] as $column) {
                    $group = (int) ($row->$column ?? 0);

                    // 0 is nobody, and -1 everybody in the categories of Kunena.
                    if ($group > 0 && !\in_array($group, $groups, true)) {
                        $bad[] = Text::sprintf('COM_KUNENAIMPORTER_CHECK_CATEGORY_GROUP', $row->name ?? $row->id, $group);
                    }
                }
            }
        }

        if ($bad) {
            $this->add('warning', Text::sprintf('COM_KUNENAIMPORTER_CHECK_CATEGORIES_ACCESS', \count($bad)),
                Text::_('COM_KUNENAIMPORTER_CHECK_CATEGORIES_ACCESS_DESC'), $bad);
        }
    }

    private function attachments(): void
    {
        $read    = 0;
        $missing = [];

        foreach ($this->rows('attachments') as $row) {
            $read++;

            if (empty($row->copypath) || !is_file($row->copypath)) {
                $missing[] = (string) ($row->filename ?? $row->id ?? '');
            }
        }

        if ($missing) {
            $this->add('warning', Text::sprintf('COM_KUNENAIMPORTER_CHECK_ATTACHMENTS_MISSING', \count($missing), $read),
                trim(Text::_('COM_KUNENAIMPORTER_CHECK_ATTACHMENTS_MISSING_DESC') . ' ' . $this->sample('attachments', $read)), $missing);
        } elseif ($read) {
            $this->add('success', Text::sprintf('COM_KUNENAIMPORTER_CHECK_ATTACHMENTS_FOUND', $read), $this->sample('attachments', $read));
        }
    }

    /**
     * The text of the messages after the conversion of the exporter: HTML which is left, and BBCode tags which Kunena
     * does not know (they are shown as they are written).
     */
    private function messages(): void
    {
        $read     = 0;
        $html     = [];
        $unknown  = [];
        $examples = [];

        foreach ($this->rows('messages') as $row) {
            $read++;
            $text = (string) ($row->message ?? '');

            // Code is shown as it is written: what is in it is no markup.
            $text = preg_replace('#\[code[^\]]*\].*?\[/code\]#is', '', $text);

            if (preg_match_all('#<(/?)([a-z][a-z0-9]*)\b[^>]*>#i', $text, $tags)) {
                foreach ($tags[2] as $tag) {
                    $tag        = strtolower($tag);
                    $html[$tag] = ($html[$tag] ?? 0) + 1;
                    $examples['<' . $tag . '>'] ??= (int) ($row->id ?? 0);
                }
            }

            if (preg_match_all('#\[/?([a-z*][a-z0-9]*)(?:[= \]])#i', $text, $tags)) {
                foreach ($tags[1] as $tag) {
                    $tag = strtolower($tag);

                    if (!\in_array($tag, self::TAGS, true)) {
                        $unknown[$tag] = ($unknown[$tag] ?? 0) + 1;
                        $examples['[' . $tag . ']'] ??= (int) ($row->id ?? 0);
                    }
                }
            }
        }

        $sample = $this->sample('messages', $read);
        $list   = static function (array $counts, string $open, string $close) use ($examples): array {
            arsort($counts);

            return array_map(
                static fn ($tag, $count) => Text::sprintf('COM_KUNENAIMPORTER_CHECK_MARKUP_ITEM', $open . $tag . $close, $count, $examples[$open . $tag . $close] ?? 0),
                array_keys($counts),
                $counts
            );
        };

        // Some HTML is fine: Kunena shows a few tags of the forums which keep HTML as text.
        if ($html) {
            $this->add('warning', Text::sprintf('COM_KUNENAIMPORTER_CHECK_MARKUP_HTML', array_sum($html)),
                trim(Text::_('COM_KUNENAIMPORTER_CHECK_MARKUP_HTML_DESC') . ' ' . $sample), $list($html, '<', '>'));
        }

        if ($unknown) {
            $this->add('warning', Text::sprintf('COM_KUNENAIMPORTER_CHECK_MARKUP_BBCODE', array_sum($unknown)),
                trim(Text::_('COM_KUNENAIMPORTER_CHECK_MARKUP_BBCODE_DESC') . ' ' . $sample), $list($unknown, '[', ']'));
        }

        if (!$html && !$unknown && $read) {
            $this->add('success', Text::sprintf('COM_KUNENAIMPORTER_CHECK_MARKUP_OK', $read), $sample);
        }
    }
}
