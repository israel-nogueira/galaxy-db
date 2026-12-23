<?php

declare(strict_types=1);

use IsraelNogueira\galaxyDB\Security\Encryption;

const GX_TEST_KEY = 'k1234567890123456789012345678901'; // 32 bytes
const GX_TEST_IV = '1234567890123456'; // 16 bytes

test('roundtrip CBC com envelope versionado', function () {
    $enc = new Encryption(GX_TEST_KEY);
    $ct = $enc->encrypt('segredo');
    assertStringContains($ct, 'GX1.');
    assertSame('segredo', $enc->decrypt($ct));
});

test('mesmo texto gera cifras diferentes (IV por mensagem)', function () {
    $enc = new Encryption(GX_TEST_KEY);
    $a = $enc->encrypt('mesmo');
    $b = $enc->encrypt('mesmo');
    assertTrue($a !== $b);
    assertSame('mesmo', $enc->decrypt($a));
    assertSame('mesmo', $enc->decrypt($b));
});

test('adulteração do envelope é detectada', function () {
    $enc = new Encryption(GX_TEST_KEY);
    $ct = $enc->encrypt('segredo');
    // Troca um char do meio por outro char base64 válido.
    $pos = 10;
    $ct[$pos] = $ct[$pos] === 'A' ? 'B' : 'A';
    expectThrowable(function () use ($enc, $ct) {
        $enc->decrypt($ct);
    }, RuntimeException::class);
});

test('chave errada não descriptografa', function () {
    $enc = new Encryption(GX_TEST_KEY);
    $ct = $enc->encrypt('segredo');
    $other = new Encryption('outra-chave-01234567890123456789');
    expectThrowable(function () use ($other, $ct) {
        $other->decrypt($ct);
    }, RuntimeException::class);
});

test('legado (IV fixo, sem envelope) continua descriptografando', function () {
    // Cifra no formato antigo: base64(aes-256-cbc cru com IV fixo).
    $legacy = base64_encode((string) openssl_encrypt(
        'dado-antigo',
        'aes-256-cbc',
        GX_TEST_KEY,
        OPENSSL_RAW_DATA,
        GX_TEST_IV
    ));
    $enc = new Encryption(GX_TEST_KEY, GX_TEST_IV);
    assertSame('dado-antigo', $enc->decrypt($legacy));
});

test('GCM usa aes-256-gcm de verdade', function () {
    $key = GX_TEST_KEY;
    $enc = new Encryption($key, null, 'GCM');
    $ct = $enc->encrypt('segredo-gcm');
    assertSame('segredo-gcm', $enc->decrypt($ct));

    // Prova independente: decodifica o envelope e abre com openssl puro.
    // Formato: 'GX1.' + base64(iv 12B || cifra || tag 16B).
    $raw = base64_decode(substr($ct, 4), true);
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, -16);
    $cipher = substr($raw, 12, -16);
    $encKey = hash_hkdf('sha256', $key, 32, 'galaxydb-enc-v1', 'galaxydb-v1');
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $encKey, OPENSSL_RAW_DATA, $iv, $tag);
    assertSame('segredo-gcm', $plain);
});

test('GCM detecta adulteração', function () {
    $enc = new Encryption(GX_TEST_KEY, null, 'GCM');
    $ct = $enc->encrypt('segredo');
    $pos = 12;
    $ct[$pos] = $ct[$pos] === 'A' ? 'B' : 'A';
    expectThrowable(function () use ($enc, $ct) {
        $enc->decrypt($ct);
    }, RuntimeException::class);
});

test('JSON roundtrip preserva IV (era quebrado)', function () {
    $enc = new Encryption(GX_TEST_KEY);
    $json = $enc->encryptToJson('via-json');
    assertSame('via-json', $enc->decryptFromJson($json));
});

test('strings vazias passam direto', function () {
    $enc = new Encryption(GX_TEST_KEY);
    assertSame('', $enc->encrypt(''));
    assertSame('', $enc->decrypt(''));
});

test('sem chave, construtor reclama', function () {
    $oldKey = getenv('GALAXY_CRYPT_KEY');
    $oldIv = getenv('GALAXY_CRYPT_IV');
    putenv('GALAXY_CRYPT_KEY');
    putenv('GALAXY_CRYPT_IV');
    try {
        expectThrowable(function () {
            new Encryption('');
        }, RuntimeException::class);
    } finally {
        if ($oldKey !== false) {
            putenv('GALAXY_CRYPT_KEY=' . $oldKey);
        }
        if ($oldIv !== false) {
            putenv('GALAXY_CRYPT_IV=' . $oldIv);
        }
    }
});

test('isEncrypted reconhece o envelope', function () {
    $enc = new Encryption(GX_TEST_KEY);
    assertTrue(Encryption::isEncrypted($enc->encrypt('x')));
});
