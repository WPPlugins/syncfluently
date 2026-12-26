<?php
if (!defined('ABSPATH')) { exit; }
final class FCPF_Security {
    private const PREFIX = 'fcpf:v1:';
    private static function key(): string {
        return hash('sha256', (defined('AUTH_KEY') ? AUTH_KEY : '') . '|' . (defined('SECURE_AUTH_KEY') ? SECURE_AUTH_KEY : '') . '|' . home_url('/'), true);
    }
    public static function encrypt(string $value): string {
        if ($value === '') return '';
        $key = self::key();
        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return self::PREFIX . 's:' . base64_encode($nonce . sodium_crypto_secretbox($value, $nonce, $key));
        }
        if (function_exists('openssl_encrypt')) {
            $iv = random_bytes(12); $tag = '';
            $cipher = openssl_encrypt($value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if ($cipher !== false) return self::PREFIX . 'o:' . base64_encode($iv . $tag . $cipher);
        }
        return '';
    }
    /** Migrate legacy credential fields as a single settings update, without plaintext fallback. */
    public static function migrate_legacy_credentials():bool {
        $settings=(array)get_option('fcpf_settings',[]);
        $replacement=$settings;
        $changed=false;
        foreach(['oauth_access_token','oauth_refresh_token','oauth_registry_key'] as $field){
            $value=(string)($settings[$field]??'');
            if($value==='' || strncmp($value,self::PREFIX,strlen(self::PREFIX))===0)continue;
            try { $encrypted=self::encrypt($value); }
            catch (Throwable $error) { return false; }
            if($encrypted==='' || strncmp($encrypted,self::PREFIX,strlen(self::PREFIX))!==0)return false;
            $replacement[$field]=$encrypted;
            $changed=true;
        }
        if(!$changed)return true;
        update_option('fcpf_settings',$replacement,false);
        $stored=(array)get_option('fcpf_settings',[]);
        foreach(['oauth_access_token','oauth_refresh_token','oauth_registry_key'] as $field){
            if((string)($stored[$field]??'')!==(string)($replacement[$field]??''))return false;
        }
        return true;
    }
    public static function decrypt(string $value): string {
        if ($value === '') return '';
        if (strpos($value, self::PREFIX) !== 0) return ''; // Legacy plaintext must be migrated before use.
        $payload = substr($value, strlen(self::PREFIX)); $mode = substr($payload, 0, 2);
        $raw = base64_decode(substr($payload, 2), true); if ($raw === false) return '';
        $key = self::key();
        if ($mode === 's:' && function_exists('sodium_crypto_secretbox_open')) {
            $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES; if (strlen($raw) <= $n) return '';
            $plain = sodium_crypto_secretbox_open(substr($raw, $n), substr($raw, 0, $n), $key); return $plain === false ? '' : $plain;
        }
        if ($mode === 'o:' && function_exists('openssl_decrypt')) {
            if (strlen($raw) <= 28) return '';
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            return $plain === false ? '' : $plain;
        }
        return '';
    }
}
