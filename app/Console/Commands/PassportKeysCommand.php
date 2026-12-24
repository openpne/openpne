<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Laravel\Passport\Console\KeysCommand;
use Laravel\Passport\Passport;

/**
 * Passport's `passport:keys`, with the pair made by OpenSSL instead of phpseclib, which composer.json leaves
 * out (docs/internals/runtime.md, "OAuth signing keys").
 */
class PassportKeysCommand extends KeysCommand
{
    /** The JWT library refuses to sign with a shorter key. */
    private const MIN_BITS = 2048;

    public function handle(): int
    {
        $public = Passport::keyPath('oauth-public.key');
        $private = Passport::keyPath('oauth-private.key');

        if ((file_exists($public) || file_exists($private)) && ! $this->option('force')) {
            $this->components->error('Encryption keys already exist. Use the --force option to overwrite them.');

            return self::FAILURE;
        }

        $bits = (int) $this->option('length');
        if ($bits < self::MIN_BITS) {
            $this->components->error('The length must be '.self::MIN_BITS.' bits or more.');

            return self::FAILURE;
        }

        $config = ['config' => resource_path('data/openssl.cnf')];
        $key = @openssl_pkey_new([...$config, 'private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false || ! @openssl_pkey_export($key, $privatePem, null, $config)) {
            $this->components->error('OpenSSL could not make the keys: '.(openssl_error_string() ?: 'it gave no reason').'.');

            return self::FAILURE;
        }

        // Written in place, so that keys made again keep their owner, which the web server may be.
        $umask = umask(0077);
        try {
            foreach ([[$private, $privatePem, 0600], [$public, openssl_pkey_get_details($key)['key'], 0660]] as [$path, $pem, $mode]) {
                if (@file_put_contents($path, $pem) !== strlen($pem) || ! @chmod($path, $mode)) {
                    $this->components->error("{$path} could not be written.");

                    return self::FAILURE;
                }
            }
        } finally {
            umask($umask);
        }

        $this->components->info('Encryption keys generated successfully.');

        return self::SUCCESS;
    }
}
