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
 * JomSocial Exporter Class
 *
 * Exports avatars from JomSocial.
 */
class CbExporter extends Exporter
{
	/**
	 * Extension name without prefix
	 *
	 * @var string
	 */
	public $extname = 'comprofiler';

	/**
	 * Display name
	 *
	 * @var string
	 */
	public $exttitle = 'CB';

	/**
	 * Minimum required version
	 *
	 * @var string or null
	 */
	protected $versionmin = '2.0';

	/**
	 * Maximum accepted version
	 *
	 * @var string or null
	 */
	protected $versionmax = null;

	/**
	 * Count total number of user profiles to be exported
	 */
	public function countAvatars()
	{
		$query = "SELECT COUNT(*)
		FROM #__comprofiler AS c
		INNER JOIN #__users AS u ON c.user_id=u.id
		WHERE u.block=0";

		return $this->getCount($query);
	}

	/**
	 * Export user profiles
	 *
	 * Returns list of user profile objects containing database fields
	 * to #__kunena_users.
	 * NOTE: copies avatars to Kunena.
	 *
	 * @param int $start Pagination start
	 * @param int $limit Pagination limit
	 *
	 * @return array
	 */
	public function &exportAvatars($start = 0, $limit = 0)
	{
		$query  = "SELECT
			user_id AS userid,
			avatar
		FROM #__comprofiler AS c
		INNER JOIN #__users AS u ON c.user_id=u.id
		WHERE u.block=0
		ORDER BY userid";
		$result = $this->getExportData($query, $start, $limit);
		$path   = JPATH_ROOT . '/images/comprofiler/';

		foreach ($result as &$profile)
		{
			if ($profile->avatar != null)
			{
				if (is_file("{$path}/{$profile->avatar}"))
				{
					$profile->copypath = "{$path}/{$profile->avatar}";
					$fileparts         = pathinfo($profile->copypath);
					$profile->avatar   = 'users/avatar' . $profile->userid . '.' . $fileparts['extension'];
				}
				else
				{
					unset($profile);
				}
			}
		}

		return $result;
	}
}
