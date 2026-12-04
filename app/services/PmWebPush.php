<?php
// app/services/PmWebPush.php - Free browser push (Web Push protocol with VAPID)
//
// Sends "tickle" pushes with no payload, so no message encryption is needed.
// The service worker then asks /api/pm/push/latest for the newest unread alert
// and shows it. Needs only PHP's openssl extension; no paid service, no extra library.

namespace App\Services;

use App\Config\Database;
use PDO;

class PmWebPush {
    private static ?array $keys = null;

    private static function keyFile(): string {
        return dirname(__DIR__, 2) . '/storage/pm_vapid.json';
    }

    /**
     * Load the VAPID key pair, creating it on first use (stored outside the public folder).
     */
    public static function keys(): ?array {
        if (self::$keys !== null) {
            return self::$keys;
        }
        $file = self::keyFile();
        if (is_file($file)) {
            $data = json_decode((string)file_get_contents($file), true);
            if (!empty($data['public']) && !empty($data['private_pem'])) {
                return self::$keys = $data;
            }
        }
        if (!function_exists('openssl_pkey_new')) {
            return null;
        }
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if (!$key) {
            return null;
        }
        openssl_pkey_export($key, $pem);
        $details = openssl_pkey_get_details($key);
        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $data = [
            'public'      => self::b64u("\x04" . $x . $y),
            'private_pem' => $pem,
            'created_at'  => date('c'),
        ];
        @file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT));
        @chmod($file, 0600);
        return self::$keys = $data;
    }

    public static function publicKey(): ?string {
        $k = self::keys();
        return $k['public'] ?? null;
    }

    public static function b64u(string $bin): string {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /**
     * Convert an ASN.1 DER ECDSA signature to the raw 64-byte r||s form JWT ES256 needs.
     */
    public static function derToRaw(string $der): string {
        $pos = 2;
        if ((ord($der[1]) & 0x80) !== 0) {
            $pos += ord($der[1]) & 0x7f;
        }
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $pos++; // 0x02 INTEGER tag
            $len = ord($der[$pos]);
            $pos++;
            $int = substr($der, $pos, $len);
            $pos += $len;
            $int = ltrim($int, "\0");
            $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
        }
        return $out;
    }

    /**
     * Signed VAPID JWT for a push service origin.
     */
    public static function vapidJwt(string $audience, ?int $now = null): ?string {
        $k = self::keys();
        if (!$k) {
            return null;
        }
        $now = $now ?? time();
        $subject = 'mailto:' . ($_ENV['ADMIN_EMAIL'] ?? 'admin@thatrank.com');
        $header = self::b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64u(json_encode(['aud' => $audience, 'exp' => $now + 12 * 3600, 'sub' => $subject]));
        $data = $header . '.' . $claims;
        $priv = openssl_pkey_get_private($k['private_pem']);
        if (!$priv || !openssl_sign($data, $der, $priv, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        return $data . '.' . self::b64u(self::derToRaw($der));
    }

    /**
     * Send one empty push. Returns the HTTP status (0 on network error).
     */
    public static function sendOne(string $endpoint): int {
        $parts = parse_url($endpoint);
        if (empty($parts['scheme']) || empty($parts['host']) || $parts['scheme'] !== 'https') {
            return 0;
        }
        $audience = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $jwt = self::vapidJwt($audience);
        if (!$jwt) {
            return 0;
        }
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => '',
            CURLOPT_HTTPHEADER     => [
                'Authorization: vapid t=' . $jwt . ', k=' . self::publicKey(),
                'TTL: 86400',
                'Urgency: normal',
                'Content-Length: 0',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 6,
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code;
    }

    /**
     * Push to every browser the user subscribed. Expired subscriptions are removed.
     * Returns the number of browsers that accepted the push.
     */
    public static function sendToUser(int $userId): int {
        $db = Database::getConnection();
        $stmt = $db->prepare("SELECT id, endpoint FROM pm_push_subscriptions WHERE user_id = :uid");
        $stmt->execute([':uid' => $userId]);
        $ok = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $sub) {
            $code = self::sendOne($sub['endpoint']);
            if ($code >= 200 && $code < 300) {
                $ok++;
                $db->prepare("UPDATE pm_push_subscriptions SET last_used_at = NOW() WHERE id = :id")->execute([':id' => $sub['id']]);
            } elseif ($code === 404 || $code === 410) {
                $db->prepare("DELETE FROM pm_push_subscriptions WHERE id = :id")->execute([':id' => $sub['id']]);
            }
        }
        return $ok;
    }
}
