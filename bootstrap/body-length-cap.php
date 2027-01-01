<?php

const OPENPNE_MAX_BODY_BYTES = 1048576;

/** Above what the longest form here sends, a profile field of 1,000 choices with some 6,000 names, and few enough that the worst names take a second or two. */
const OPENPNE_MAX_BODY_KEYS = 10000;

const OPENPNE_BODY_TOO_LARGE_HEADERS = [
    'Content-Type' => 'application/json',
    'X-Content-Type-Options' => 'nosniff',
    // Spelled as Symfony's ResponseHeaderBag normalises `no-store`, so both refusals send the same value.
    'Cache-Control' => 'no-store, private',
];

const OPENPNE_BODY_TOO_LARGE_BODY = '{"message":"The request body is too large."}';

/**
 * True when a JSON body names more keys than the limit, over all of its objects: PHP decodes names chosen
 * to share a hash bucket in time that grows with the square of their number. A colon outside a string
 * stands for each name, so nothing is decoded to count them.
 */
function openpne_json_keys_exceed(string $json): bool
{
    $length = strlen($json);
    $keys = 0;

    for ($at = strcspn($json, '":'); $at < $length; $at += strcspn($json, '":', $at)) {
        if ($json[$at++] === ':') {
            if (++$keys > OPENPNE_MAX_BODY_KEYS) {
                return true;
            }

            continue;
        }

        for ($at += strcspn($json, '"\\', $at); $at < $length && $json[$at] === '\\'; $at += strcspn($json, '"\\', $at)) {
            $at += 2;
        }
        $at++;
    }

    return false;
}

/**
 * True when the declared length or what arrives passes the limit, or the body is not an open stream, or
 * $json and it names too many keys;
 * reads one byte past the limit at most and leaves the stream part-read (docs/internals/security.md, "Request body length").
 *
 * @param  array<array-key, mixed>  $server
 */
function openpne_body_exceeds(array $server, mixed $body, bool $json = true): bool
{
    $declared = $server['CONTENT_LENGTH'] ?? null;
    if ((is_int($declared) || (is_string($declared) && ctype_digit($declared))) && (int) $declared > OPENPNE_MAX_BODY_BYTES) {
        return true;
    }

    if (! is_resource($body)) {
        return true;
    }

    $read = (string) stream_get_contents($body, OPENPNE_MAX_BODY_BYTES + 1);

    return strlen($read) > OPENPNE_MAX_BODY_BYTES || ($json && openpne_json_keys_exceed($read));
}

/**
 * A form type is cut where PHP's own form parser cuts it, and stays in scope when either header names
 * JSON, as Laravel would decode it (docs/internals/security.md, "Request body length").
 *
 * @param  array<array-key, mixed>  $server
 */
function openpne_body_length_exceeded(array $server, mixed $body = null): bool
{
    $type = is_string($server['CONTENT_TYPE'] ?? null) ? $server['CONTENT_TYPE'] : '';
    $headerType = is_string($server['HTTP_CONTENT_TYPE'] ?? null) ? $server['HTTP_CONTENT_TYPE'] : '';
    $mediaType = strtolower(preg_split('/[;, ]/', $type, 2)[0]);
    $namesJson = (bool) preg_match('#[/+]json#i', $type.' '.$headerType);

    if (in_array($mediaType, ['application/x-www-form-urlencoded', 'multipart/form-data'], true) && ! $namesJson) {
        return false;
    }

    if ($body !== null) {
        return openpne_body_exceeds($server, $body, $namesJson);
    }

    $input = @fopen('php://input', 'rb');
    $exceeds = openpne_body_exceeds($server, $input, $namesJson);
    if (is_resource($input)) {
        fclose($input);
    }

    return $exceeds;
}

function openpne_send_body_too_large(): void
{
    http_response_code(413);
    foreach (OPENPNE_BODY_TOO_LARGE_HEADERS as $name => $value) {
        header("{$name}: {$value}");
    }
    echo OPENPNE_BODY_TOO_LARGE_BODY;
}

function openpne_refuse_body_length(): never
{
    openpne_send_body_too_large();

    exit;
}
