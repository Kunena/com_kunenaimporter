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

use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;

/**
 * Writes the rows of the exporters into the tables of Kunena 8.
 *
 * The exporters give the columns of Kunena 3 and 4 (pub_access, rank_title, ICQ...). Kunena 6 to 8 renamed most of them into
 * camelCase (pubAccess, rankTitle) and moved the social networks into one JSON column (socials). A column is matched by its
 * name, then by its name without underscores and case (pub_access = pubAccess), then by the renames below; what is left has no
 * place in Kunena 8 and is dropped (logged once a table).
 *
 * @since  8.0.0
 */
final class KunenaWriter
{
    /**
     * Columns of Kunena 3 and 4 which have another name in Kunena 8.
     *
     * @var array<string, array<string, string>>
     */
    private const array RENAMES = [
        '#__kunena_categories' => [
            'parent'        => 'parentid',
            'id_last_msg'   => 'last_post_id',
            'time_last_msg' => 'last_post_time',
            'cat_emoticon'  => 'icon_id',
        ],
        '#__kunena_users' => [
            'personaltext' => 'personalText',
        ],
    ];

    /**
     * The social networks of a profile in Kunena 3 and 4 and their key in the socials column of Kunena 8. A network which
     * Kunena 8 does not know (ICQ, MSN...) is left out when Kunena reads the column.
     *
     * @var array<string, string>
     */
    private const array SOCIALS = [
        'twitter' => 'x_social', 'facebook' => 'facebook', 'myspace' => 'myspace', 'linkedin' => 'linkedin',
        'delicious' => 'delicious', 'friendfeed' => 'friendfeed', 'digg' => 'digg', 'blogspot' => 'blogspot',
        'flickr' => 'flickr', 'bebo' => 'bebo', 'instagram' => 'instagram', 'qq' => 'qqsocial', 'qzone' => 'qzone',
        'weibo' => 'weibo', 'wechat' => 'wechat', 'vk' => 'vk', 'telegram' => 'telegram', 'apple' => 'apple',
        'microsoft' => 'microsoft', 'icq' => 'icq', 'aim' => 'aim', 'yim' => 'yim', 'msn' => 'msn', 'gtalk' => 'gtalk',
        'skype' => 'skype', 'google' => 'google', 'whatsapp' => 'whatsapp', 'youtube' => 'youtube', 'ok' => 'ok',
        'github' => 'github', 'mastodon' => 'mastodon',
    ];

    /** @var array<string, array<string, object>> The columns of a table by their real name. */
    private array $columns = [];

    /** @var array<string, array<string, string>> The real name of a column by its folded name. */
    private array $folded = [];

    /** @var array<string, true> The columns which were dropped, logged once. */
    private array $dropped = [];

    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    /**
     * The row of an exporter as a row of the Kunena 8 table.
     */
    public function normalize(string $table, object $row): object
    {
        $this->loadColumns($table);

        $source = get_object_vars($row);

        if ($table === '#__kunena_users') {
            $source = $this->moveSocials($source);
        }

        $result = new \stdClass();

        foreach ($source as $name => $value) {
            $column = $this->column($table, (string) $name);

            if ($column === null) {
                $this->drop($table, (string) $name);

                continue;
            }

            if (\is_string($value) && str_starts_with($value, '0000-00-00')) {
                $value = null;
            }

            $info = $this->columns[$table][$column];

            if ($value === null && $info->Null === 'NO') {
                if ($info->Default !== null) {
                    // The default of the column applies.
                    continue;
                }

                $value = self::emptyValue($info);
            }

            $result->$column = $value;
        }

        // A column without a default which the forum has no value for (the icon or the topic template of a category): MySQL
        // in strict mode refuses the row without it.
        foreach ($this->columns[$table] as $column => $info) {
            if (!property_exists($result, $column) && $info->Null === 'NO' && $info->Default === null
                && !str_contains((string) $info->Extra, 'auto_increment')
            ) {
                $result->$column = self::emptyValue($info);
            }
        }

        return $result;
    }

    private static function emptyValue(object $info): int|string
    {
        return preg_match('/int|decimal|float|double/i', $info->Type) ? 0 : '';
    }

    /**
     * Insert the row of an exporter into a Kunena 8 table.
     */
    public function insert(string $table, object $row): void
    {
        $normalized = $this->normalize($table, $row);

        $this->db->insertObject($table, $normalized);
    }

    /**
     * Whether a column (of Kunena 8) is in the table.
     */
    public function hasColumn(string $table, string $column): bool
    {
        $this->loadColumns($table);

        return isset($this->columns[$table][$column]);
    }

    private function column(string $table, string $name): ?string
    {
        if (isset($this->columns[$table][$name])) {
            return $name;
        }

        $renamed = self::RENAMES[$table][strtolower($name)] ?? null;

        if ($renamed !== null && isset($this->columns[$table][$renamed])) {
            return $renamed;
        }

        return $this->folded[$table][self::fold($name)] ?? null;
    }

    /**
     * Move the social networks of a profile of Kunena 3 or 4 (ICQ, TWITTER...) into the socials column of Kunena 8.
     *
     * @param   array<string, mixed>  $source  The columns of the exporter.
     *
     * @return  array<string, mixed>
     */
    private function moveSocials(array $source): array
    {
        $socials = [];

        foreach ($source as $name => $value) {
            $key = self::SOCIALS[strtolower((string) $name)] ?? null;

            if ($key === null || isset($this->columns['#__kunena_users'][$name])) {
                continue;
            }

            unset($source[$name]);

            if ($value !== null && trim((string) $value) !== '') {
                $socials[$key] = trim((string) $value);
            }
        }

        // Kunena 8 reads a plain value as the name of the user on that network.
        if ($socials && empty($source['socials'])) {
            $source['socials'] = json_encode($socials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $source;
    }

    private function loadColumns(string $table): void
    {
        if (isset($this->columns[$table])) {
            return;
        }

        $this->columns[$table] = $this->db->getTableColumns($table, false);
        $this->folded[$table]  = [];

        foreach (array_keys($this->columns[$table]) as $column) {
            $this->folded[$table][self::fold($column)] = $column;
        }
    }

    private function drop(string $table, string $name): void
    {
        if (isset($this->dropped[$table . '.' . $name])) {
            return;
        }

        $this->dropped[$table . '.' . $name] = true;

        Log::add(\sprintf('The column %s has no place in %s of Kunena 8: its value is not imported.', $name, $table), Log::INFO, 'kunena-import');
    }

    private static function fold(string $name): string
    {
        return strtolower(str_replace('_', '', $name));
    }
}
