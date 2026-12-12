<?php

/**
 * Kunena Importer authentication plugin
 *
 * @package     Kunena.plg_authentication_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Plugin\Authentication\Kunenaimporter;

\defined('_JEXEC') or die;

/**
 * Checks a password against the hash which the importer kept from the forum.
 *
 * The importer stores the hash with the forum in front: phpbb3::<hash>, phpbb2::<md5>, smf2::<salt>:<hash>, mybb::<salt>:<hash>,
 * bbpress::<hash>, flarum::<hash>, vbulletin::<salt>:<md5>, fluxbb::<salt>:<sha1 or md5>, meela::<hash>,
 * postnuke::<hash>.
 *
 * @since  8.0.0
 */
final class PasswordVerifier
{
    private const string ITOA64 = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /**
     * @param   string  $password  The password which the user typed.
     * @param   string  $stored    The hash of the forum, with the forum in front.
     * @param   string  $username  The username in the forum (SMF salts its hash with it).
     */
    public static function verify(string $password, string $stored, string $username = ''): bool
    {
        if ($password === '' || !str_contains($stored, '::')) {
            return false;
        }

        [$forum, $hash] = explode('::', $stored, 2);

        if ($hash === '') {
            return false;
        }

        return match ($forum) {
            'phpbb3'   => self::phpbb3($password, $hash),
            'phpbb2'   => self::phpbb2($password, $hash),
            'smf2'     => self::smf2($password, $hash, $username),
            'mybb'     => self::mybb($password, $hash),
            'bbpress'  => self::bbpress($password, $hash),
            'flarum'   => self::flarum($password, $hash),
            'vbulletin' => self::vbulletin($password, $hash),
            'fluxbb'   => self::fluxbb($password, $hash),
            'meela'    => self::meela($password, $hash),
            'postnuke' => self::postnuke($password, $hash),
            default    => false,
        };
    }

    /**
     * phpBB 3.0 has phpass ($H$), phpBB 3.1 and later bcrypt or argon2, and $CP$ for a password of phpBB2 which was not
     * converted yet.
     */
    private static function phpbb3(string $password, string $hash): bool
    {
        if (str_starts_with($hash, '$CP$')) {
            return self::phpbb2($password, substr($hash, 4));
        }

        if (str_starts_with($hash, '$H$') || str_starts_with($hash, '$P$')) {
            return self::phpass($password, $hash);
        }

        if (str_starts_with($hash, '$2') || str_starts_with($hash, '$argon2')) {
            return password_verify($password, $hash);
        }

        // phpBB 3.0 before its phpass: md5.
        return self::md5($password, $hash);
    }

    /**
     * phpBB2 used md5. A converted password of phpBB2 is the md5 of its text in Windows-1252 with addslashes.
     */
    private static function phpbb2(string $password, string $hash): bool
    {
        if (str_starts_with($hash, '$H$') || str_starts_with($hash, '$P$')) {
            return self::phpass($password, $hash);
        }

        $candidates = [$password, addslashes($password)];
        $cp1252     = @mb_convert_encoding($password, 'Windows-1252', 'UTF-8');

        if (\is_string($cp1252)) {
            $candidates[] = $cp1252;
            $candidates[] = addslashes($cp1252);
        }

        foreach (array_unique($candidates) as $candidate) {
            if (self::md5($candidate, $hash)) {
                return true;
            }
        }

        return false;
    }

    /**
     * SMF 2.0 stores sha1(lowercase username . password), SMF 2.1 bcrypt of the same text.
     */
    private static function smf2(string $password, string $hash, string $username): bool
    {
        // The salt of SMF is in front, it is not part of the hash.
        $pos  = strpos($hash, ':');
        $hash = $pos === false ? $hash : substr($hash, $pos + 1);
        $text = mb_strtolower($username, 'UTF-8') . $password;

        if (str_starts_with($hash, '$2') || str_starts_with($hash, '$argon2')) {
            return password_verify($text, $hash);
        }

        return \strlen($hash) === 40 && hash_equals(strtolower($hash), sha1($text));
    }

    /**
     * MyBB 1.8 stores md5(md5(salt) . md5(password)); a hashing plugin (or MyBB 1.9, with password_algorithm) bcrypt or argon2.
     * The importer writes mybb::<salt>:<hash>: no hash has a colon, the salt is what is before the last one.
     */
    private static function mybb(string $password, string $hash): bool
    {
        $pos = strrpos($hash, ':');

        if ($pos === false) {
            return false;
        }

        $legacy = md5(md5(substr($hash, 0, $pos)) . md5($password));
        $hash   = substr($hash, $pos + 1);

        if (str_starts_with($hash, '$2') || str_starts_with($hash, '$argon2')) {
            // A plugin can also hash the old hash of MyBB, to convert the passwords without knowing them.
            return password_verify($password, $hash) || password_verify($legacy, $hash);
        }

        return \strlen($hash) === 32 && hash_equals(strtolower($hash), $legacy);
    }

    /**
     * WordPress (bbPress): $wp$2y$ (WordPress 6.8 and later: bcrypt of the base64 of the HMAC-SHA384 of the password, with the
     * key wp-sha384), phpass $P$ before, md5 in old sites (any hash of 32 characters or less), and password_verify() for the
     * other hashes of PHP (bcrypt of a plugin).
     */
    private static function bbpress(string $password, string $hash): bool
    {
        if (\strlen($hash) <= 32) {
            return self::md5($password, $hash);
        }

        if (\strlen($password) > 4096) {
            return false;
        }

        if (str_starts_with($hash, '$wp')) {
            return password_verify(base64_encode(hash_hmac('sha384', $password, 'wp-sha384', true)), substr($hash, 3));
        }

        if (str_starts_with($hash, '$P$') || str_starts_with($hash, '$H$')) {
            return self::phpass($password, $hash);
        }

        return password_verify($password, $hash);
    }

    /**
     * Flarum (Laravel's BcryptHasher) stores password_hash($password, PASSWORD_BCRYPT): $2y$, cost 10 by default.
     */
    private static function flarum(string $password, string $hash): bool
    {
        if (str_starts_with($hash, '$2') || str_starts_with($hash, '$argon2')) {
            return password_verify($password, $hash);
        }

        return false;
    }

    /**
     * vBulletin 3 and 4 store md5(md5(password) . salt). The importer writes vbulletin::<salt>:<md5>: the salt (printable
     * ASCII, ':' too) is before the last ':'.
     */
    private static function vbulletin(string $password, string $hash): bool
    {
        $pos = strrpos($hash, ':');

        if ($pos === false || \strlen($hash) - $pos - 1 !== 32) {
            return false;
        }

        $salt = substr($hash, 0, $pos);
        $md5  = strtolower(substr($hash, $pos + 1));

        // vBulletin trims the password, and hashes the text which the browser sent in the charset of the board: UTF-8, or
        // Windows-1252 with the other characters as &#n; (its md5 JavaScript).
        $candidates   = [$password, trim($password)];
        $candidates[] = preg_replace_callback('/[^\x00-\x7F]/u', static fn ($c) => '&#' . mb_ord($c[0], 'UTF-8') . ';', $password);
        $cp1252       = @mb_convert_encoding($password, 'Windows-1252', 'UTF-8');

        if (\is_string($cp1252) && mb_convert_encoding($cp1252, 'UTF-8', 'Windows-1252') === $password) {
            $candidates[] = $cp1252;
        } else {
            // Characters outside Windows-1252 as entities, the others as bytes of Windows-1252.
            $candidates[] = preg_replace_callback('/[^\x00-\x7F]/u', static function ($c) {
                $b = @mb_convert_encoding($c[0], 'Windows-1252', 'UTF-8');

                return \is_string($b) && $b !== '?' && mb_convert_encoding($b, 'UTF-8', 'Windows-1252') === $c[0] ? $b : '&#' . mb_ord($c[0], 'UTF-8') . ';';
            }, $password);
        }

        foreach (array_unique($candidates) as $candidate) {
            if (hash_equals($md5, md5(md5($candidate) . $salt))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Joomla 3 (Meela, Kunena 4 and 5 sites), as Joomla 3.10's UserHelper::verifyPassword(): bcrypt ($2y$) and argon2
     * ($argon2i$, $argon2id$) with password_verify(), phpass ($P$), {SHA256}<sha256(password . salt)>:<salt>, and
     * md5(password . salt):salt (also md5 without salt, and md5 followed by a lone colon).
     */
    private static function meela(string $password, string $hash): bool
    {
        if (str_starts_with($hash, '$P$')) {
            return self::phpass($password, $hash);
        }

        if (str_starts_with($hash, '$2') || str_starts_with($hash, '$argon2')) {
            return password_verify($password, $hash);
        }

        // The salt is what follows the first colon (Joomla: explode(':', $hash)[1]).
        $parts = explode(':', $hash);
        $salt  = $parts[1] ?? '';

        if (str_starts_with($hash, '{SHA256}')) {
            $test = '{SHA256}' . ($salt ? hash('sha256', $password . $salt) . ':' . $salt : hash('sha256', $password));

            return hash_equals($hash, $test);
        }

        // Without a salt, a colon at the end of the hash stays (Joomla compares the whole text).
        $test = md5($password . $salt) . ($salt ? ':' . $salt : (str_contains($hash, ':') ? ':' : ''));

        return hash_equals($hash, $test);
    }

    /**
     * PostNuke stored md5 (0.7) or sha1, sha256 (0.8: method$salt$hash) of the password.
     */
    private static function postnuke(string $password, string $hash): bool
    {
        if (preg_match('/^(\d+)\$([^$]*)\$([0-9a-f]+)$/i', $hash, $parts)) {
            $algo = ['1' => 'md5', '5' => 'sha1', '8' => 'sha256'][$parts[1]] ?? null;

            return $algo !== null && hash_equals(strtolower($parts[3]), hash($algo, $parts[2] . $password));
        }

        return match (\strlen($hash)) {
            32      => self::md5($password, $hash),
            40      => hash_equals(strtolower($hash), sha1($password)),
            64      => hash_equals(strtolower($hash), hash('sha256', $password)),
            default => false,
        };
    }

    private static function md5(string $password, string $hash): bool
    {
        return \strlen($hash) === 32 && hash_equals(strtolower($hash), md5($password));
    }

    /**
     * The portable hash of phpass, which phpBB 3.0 writes as $H$ and WordPress as $P$.
     */
    private static function phpass(string $password, string $hash): bool
    {
        if (\strlen($hash) !== 34) {
            return false;
        }

        $countLog2 = strpos(self::ITOA64, $hash[3]);

        if ($countLog2 === false || $countLog2 < 7 || $countLog2 > 30) {
            return false;
        }

        $count = 1 << $countLog2;
        $salt  = substr($hash, 4, 8);
        $value = md5($salt . $password, true);

        do {
            $value = md5($value . $password, true);
        } while (--$count);

        return hash_equals($hash, substr($hash, 0, 12) . self::encode64($value, 16));
    }

    private static function encode64(string $input, int $count): string
    {
        $output = '';
        $i      = 0;

        do {
            $value = \ord($input[$i++]);
            $output .= self::ITOA64[$value & 0x3f];

            if ($i < $count) {
                $value |= \ord($input[$i]) << 8;
            }

            $output .= self::ITOA64[($value >> 6) & 0x3f];

            if ($i++ >= $count) {
                break;
            }

            if ($i < $count) {
                $value |= \ord($input[$i]) << 16;
            }

            $output .= self::ITOA64[($value >> 12) & 0x3f];

            if ($i++ >= $count) {
                break;
            }

            $output .= self::ITOA64[($value >> 18) & 0x3f];
        } while ($i < $count);

        return $output;
    }

    /**
     * FluxBB 1.4 and 1.5 store sha1(password) (md5 left from FluxBB 1.2); PunBB 1.4, and FluxBB upgraded from 1.3-legacy,
     * sha1(salt . sha1(password)). The importer writes fluxbb::<salt>:<hash>: the salt of PunBB can have a colon, the hash
     * (hex) has none, so the salt is what is before the last one.
     */
    private static function fluxbb(string $password, string $hash): bool
    {
        $pos = strrpos($hash, ':');

        if ($pos === false) {
            return false;
        }

        $salt = substr($hash, 0, $pos);
        $hash = strtolower(substr($hash, $pos + 1));

        if ($salt !== '' && \strlen($hash) === 40 && hash_equals($hash, sha1($salt . sha1($password)))) {
            return true;
        }

        return match (\strlen($hash)) {
            40      => hash_equals($hash, sha1($password)),
            32      => hash_equals($hash, md5($password)),
            default => false,
        };
    }
}
