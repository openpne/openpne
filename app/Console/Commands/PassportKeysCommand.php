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

        $umask = umask(0077);
        try {
            $unwritten = self::write([$private => $privatePem, $public => openssl_pkey_get_details($key)['key']]);
        } finally {
            umask($umask);
        }
        if ($unwritten !== null) {
            $this->components->error("{$unwritten} could not be written.");

            return self::FAILURE;
        }

        if (! @chmod($private, 0600) || ! @chmod($public, 0660)) {
            $this->components->warn('The keys were made, but their permissions could not be set. Only their owner can do that: the private key should be 0600.');
        }

        $this->components->info('Encryption keys generated successfully.');

        return self::SUCCESS;
    }

    /**
     * Written in place, so that keys made again keep their owner, which the web server may be; and both are opened
     * before either is changed, because a new half beside an old one ends every connection.
     *
     * @param  array<string, string>  $files  path => contents
     * @return string|null the path that could not be written
     */
    private static function write(array $files): ?string
    {
        $handles = $made = [];
        foreach (array_keys($files) as $path) {
            $isNew = ! file_exists($path);
            $handle = @fopen($path, 'c');
            if ($handle === false) {
                array_map(unlink(...), $made);

                return $path;
            }
            $handles[$path] = $handle;
            if ($isNew) {
                $made[] = $path;
            }
        }

        foreach ($files as $path => $contents) {
            // Flushed, as a full disk may be known only then.
            if (! ftruncate($handles[$path], 0) || @fwrite($handles[$path], $contents) !== strlen($contents) || ! @fflush($handles[$path])) {
                array_map(unlink(...), $made);

                return $path;
            }
        }

        return null;
    }
}
