<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\Exporter;

\defined('_JEXEC') or die;

/**
 * PNphpBB2 is phpBB2 in PostNuke: everything but the users is exported as for phpBB2.
 */
class Pnphpbb2Exporter extends Phpbb2Exporter
{
	/**
	 * The addresses of the old forum, for the redirect of its links. PNphpBB2, a module of PostNuke: index.php?name=PNphpBB2&file=viewtopic&p= (or modules.php?op=modload&...).
	 *
	 * @return  string[]
	 */
	public static function getRedirects(): array
	{
		return [
			'#\?(?=.*\bname=PNphpBB2\b)(?=.*\bfile=viewtopic\b)(?:.*&)?p=(?<message>\d+)#i',
			'#\?(?=.*\bname=PNphpBB2\b)(?=.*\bfile=viewtopic\b)(?:.*&)?t=(?<topic>\d+)#i',
			'#\?(?=.*\bname=PNphpBB2\b)(?=.*\bfile=viewforum\b)(?:.*&)?f=(?<category>\d+)#i',
			'#\?(?=.*\bname=PNphpBB2\b)(?=.*\bfile=profile\b)(?:.*&)?u=(?<user>\d+)#i',
		];
	}

	/**
	 * Extension name
	 *
	 * @var string
	 */
	public $extname = 'pnphpbb2';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'PNphpBB2';

	/**
	 * Minimum required version
	 *
	 * @var string or null
	 */
	protected $versionmin = '2.2i-p3';

	/**
	 * Maximum accepted version
	 *
	 * @var string or null
	 */
	protected $versionmax = null;

	/**
	 * Get component version
	 */
	public function getVersion()
	{
		$query = "SELECT config_value FROM #__config WHERE config_name='pnphpbb2_version'";
		$this->ext_database->setQuery($query);
		$version = $this->ext_database->loadResult();

		return $version;
	}

	public function countUsers()
	{
		$prefix = $this->ext_database->getPrefix();
		$prefix = substr($prefix, 0, strpos($prefix, '_phpbb_'));

		$query = "SELECT COUNT(*)
		FROM #__users AS f
		LEFT JOIN {$prefix}_users AS u ON u.pn_uid = user_id
		WHERE user_id > 0 && user_lastvisit>0";

		return $this->getCount($query);
	}

	public function &exportUsers($start = 0, $limit = 0)
	{
		$prefix = $this->ext_database->getPrefix();
		$prefix = substr($prefix, 0, strpos($prefix, '_phpbb_'));

		$query = "SELECT
			u.pn_uid AS extid,
			u.pn_uname AS extusername,
			u.pn_uname AS name,
			u.pn_uname AS username,
			u.pn_email AS email,
			CONCAT('postnuke::', u.pn_pass) AS password,
			IF(f.user_level=1, 'Administrator', 'Registered') AS usertype,
			IF(b.ban_userid > 0 OR f.user_active = 0, 1, 0) AS block,
			FROM_UNIXTIME(LEAST(u.pn_user_regdate, f.user_regdate)) AS registerDate,
			IF(f.user_lastvisit>0, FROM_UNIXTIME(f.user_lastvisit), '0000-00-00 00:00:00') AS lastvisitDate,
			NULL AS params
		FROM #__users AS f
		LEFT JOIN {$prefix}_users AS u ON u.pn_uid = user_id
		LEFT OUTER JOIN #__banlist AS b ON u.pn_uid = b.ban_userid
		WHERE user_id > 0
		ORDER BY u.pn_uid";

		$result = $this->getExportData($query, $start, $limit, 'extid');

		foreach ($result as &$row)
		{
			$this->parseText($row->extusername);
			$this->parseText($row->name);
			$this->parseText($row->username);
			$this->parseText($row->email);
		}

		return $result;
	}
}
