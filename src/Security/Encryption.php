<?php

declare(strict_types=1);

namespace IsraelNogueira\galaxyDB\Security;

/**
 * -------------------------------------------------------------------------
 * Class Encryption
 * -------------------------------------------------------------------------
 * 
 * Responsável por criptografia e descriptografia de dados usando AES-256-CBC.
 * Utiliza chaves definidas em variáveis de ambiente para maior segurança.
 * 
 * @package IsraelNogueira\galaxyDB\Security
 * @author Israel Nogueira <israel@feats.com>
 * @license MIT
 * @copyright 2023 Israel Nogueira
 * -------------------------------------------------------------------------
 */
class Encryption
{
    /**
     * Algoritmo de criptografia utilizado (modo CBC + caminho legado)
     */
    private const CIPHER = 'aes-256-cbc';

    /**
     * Algoritmo autenticado utilizado no modo GCM
     */
    private const GCM_CIPHER = 'aes-256-gcm';

    /**
     * Algoritmo de hash para derivação de chave
     */
    private const HASH_ALGO = 'sha256';

    /**
     * Prefixo do envelope v1. Faz parte do contrato do formato:
     * testes e integrações podem depender dele para detectar a versão.
     *
     * Formato: 'GX1.' + base64(IV || CIFRA || AUTH), onde
     * - CBC: IV de 16 bytes aleatórios, AUTH = HMAC-SHA256(IV||CIFRA, macKey);
     * - GCM: IV de 12 bytes aleatórios, AUTH = tag GCM de 16 bytes.
     */
    private const ENVELOPE_PREFIX = 'GX1.';

    private const HKDF_SALT = 'galaxydb-v1';
    private const HKDF_INFO_ENC = 'galaxydb-enc-v1';
    private const HKDF_INFO_MAC = 'galaxydb-mac-v1';

    private const GCM_IV_LENGTH = 12;
    private const GCM_TAG_LENGTH = 16;
    private const HMAC_LENGTH = 32;

    /**
     * Chave de criptografia
     * 
     * @var string
     */
    private string $key;

    /**
     * Vetor de inicialização (IV)
     * 
     * @var string
     */
    private string $iv;

    /**
     * Tamanho do IV em bytes
     */
    private int $ivLength;

    /**
     * Modo de operação (CBC ou GCM)
     */
    private string $mode = 'CBC';

    /**
     * Tag de autenticação para GCM
     */
    private ?string $tag = null;

    /**
     * Construtor
     * 
     * @param string|null $key Chave de criptografia (usa GALAXY_CRYPT_KEY do .env se null)
     * @param string|null $iv Vetor de inicialização (usa GALAXY_CRYPT_IV do .env se null)
     * @param string $mode Modo de operação (CBC ou GCM)
     * @throws \RuntimeException Se cipher não estiver disponível
     */
    public function __construct(
        ?string $key = null,
        ?string $iv = null,
        string $mode = 'CBC'
    ) {
        // Define modo
        $this->mode = strtoupper($mode);
        if (!in_array($this->mode, ['CBC', 'GCM'], true)) {
            $this->mode = 'CBC';
        }

        // Verifica disponibilidade do cipher do modo (sem fallback silencioso)
        $cipher = $this->mode === 'GCM' ? self::GCM_CIPHER : self::CIPHER;
        if (!in_array($cipher, openssl_get_cipher_methods(), true)) {
            throw new \RuntimeException(
                "Cipher {$cipher} não está disponível no sistema"
            );
        }

        // Obtém chave (getenv retorna false quando ausente: normaliza para null)
        if ($key === null) {
            $envKey = getenv('GALAXY_CRYPT_KEY');
            $key = is_string($envKey) && $envKey !== '' ? $envKey : null;
        }

        if ($key === null || $key === '') {
            throw new \RuntimeException("Chave de criptografia não configurada");
        }

        // Deriva chave curta (mesma regra do formato legado)
        $this->key = strlen($key) < 32 ? $this->deriveKey($key) : $key;

        // IV da instância: usado só pelo caminho legado. O envelope v1
        // gera um IV aleatório por mensagem e o embute no payload.
        if ($iv === null) {
            $envIv = getenv('GALAXY_CRYPT_IV');
            $iv = is_string($envIv) && $envIv !== '' ? $envIv : null;
        }

        $this->ivLength = openssl_cipher_iv_length(self::CIPHER);

        if ($iv === null || strlen($iv) < $this->ivLength) {
            $iv = $this->generateIV();
        }

        $this->iv = $iv;
    }

    /**
     * Deriva chave de 32 bytes a partir de uma string
     * 
     * @param string $key Chave original
     * @return string Chave derivada
     */
    private function deriveKey(string $key): string
    {
        return hash(self::HASH_ALGO, $key, true);
    }

    /**
     * Gera vetor de inicialização aleatório
     * 
     * @return string IV gerado
     */
    private function generateIV(): string
    {
        return openssl_random_pseudo_bytes($this->ivLength);
    }

    /**
     * Criptografa dados no envelope v1 (IV aleatório por mensagem).
     *
     * - CBC: AES-256-CBC + HMAC-SHA256 (encrypt-then-MAC);
     * - GCM: AES-256-GCM com tag de 16 bytes.
     * Chaves de cifra e MAC são derivadas via HKDF da chave configurada.
     *
     * @param mixed $data Dados a serem criptografados
     * @param bool $encodeBase64 Se deve codificar o payload em base64
     * @return string Envelope 'GX1.' + payload
     * @throws \RuntimeException Se falhar a criptografia
     */
    public function encrypt(mixed $data, bool $encodeBase64 = true): string
    {
        $dataString = (string) $data;

        if ($dataString === '') {
            return '';
        }

        $this->tag = null;
        $encKey = $this->encryptionKey();

        if ($this->mode === 'GCM') {
            $iv = random_bytes(self::GCM_IV_LENGTH);
            $tag = '';
            $encrypted = openssl_encrypt(
                $dataString,
                self::GCM_CIPHER,
                $encKey,
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                '',
                self::GCM_TAG_LENGTH
            );

            if ($encrypted === false || strlen($tag) !== self::GCM_TAG_LENGTH) {
                throw new \RuntimeException(
                    "Falha na criptografia: " . openssl_error_string()
                );
            }

            $this->tag = $tag;
            $payload = $iv . $encrypted . $tag;
        } else {
            $iv = random_bytes($this->ivLength);
            $encrypted = openssl_encrypt(
                $dataString,
                self::CIPHER,
                $encKey,
                OPENSSL_RAW_DATA,
                $iv
            );

            if ($encrypted === false) {
                throw new \RuntimeException(
                    "Falha na criptografia: " . openssl_error_string()
                );
            }

            $payload = $iv . $encrypted;
            $payload .= hash_hmac(self::HASH_ALGO, $payload, $this->macKey(), true);
        }

        return self::ENVELOPE_PREFIX . ($encodeBase64 ? base64_encode($payload) : $payload);
    }

    /**
     * Descriptografa envelope v1 ou cifra legada (IV fixo, sem autenticação).
     *
     * @param string $data Dados criptografados
     * @param bool $encodedBase64 Se o payload está em base64
     * @return string Dados descriptografados
     * @throws \RuntimeException Se falhar a descriptografia ou a autenticação
     */
    public function decrypt(string $data, bool $encodedBase64 = true): string
    {
        if ($data === '') {
            return '';
        }

        if (str_starts_with($data, self::ENVELOPE_PREFIX)) {
            return $this->decryptEnvelope(substr($data, strlen(self::ENVELOPE_PREFIX)), $encodedBase64);
        }

        return $this->decryptLegacy($data, $encodedBase64);
    }

    /**
     * Abre e autentica um envelope v1.
     */
    private function decryptEnvelope(string $payload, bool $encodedBase64): string
    {
        $bin = $encodedBase64 ? base64_decode($payload, true) : $payload;

        if ($bin === false || $bin === '') {
            throw new \RuntimeException("Envelope inválido para descriptografia");
        }

        if ($this->mode === 'GCM') {
            $minLength = self::GCM_IV_LENGTH + self::GCM_TAG_LENGTH + 1;
            if (strlen($bin) < $minLength) {
                throw new \RuntimeException("Envelope GCM inválido ou adulterado");
            }

            $iv = substr($bin, 0, self::GCM_IV_LENGTH);
            $tag = substr($bin, -self::GCM_TAG_LENGTH);
            $encryptedData = substr($bin, self::GCM_IV_LENGTH, -self::GCM_TAG_LENGTH);

            $decrypted = openssl_decrypt(
                $encryptedData,
                self::GCM_CIPHER,
                $this->encryptionKey(),
                OPENSSL_RAW_DATA,
                $iv,
                $tag
            );

            if ($decrypted === false) {
                throw new \RuntimeException("Falha na descriptografia: dados adulterados ou chave incorreta");
            }

            $this->tag = $tag;

            return $decrypted;
        }

        $minLength = $this->ivLength + self::HMAC_LENGTH + 1;
        if (strlen($bin) < $minLength) {
            throw new \RuntimeException("Envelope CBC inválido ou adulterado");
        }

        $iv = substr($bin, 0, $this->ivLength);
        $mac = substr($bin, -self::HMAC_LENGTH);
        $signed = substr($bin, 0, -self::HMAC_LENGTH);
        $encryptedData = substr($signed, $this->ivLength);

        $expected = hash_hmac(self::HASH_ALGO, $signed, $this->macKey(), true);
        if (!hash_equals($expected, $mac)) {
            throw new \RuntimeException("Falha na autenticação: dados adulterados ou chave incorreta");
        }

        $decrypted = openssl_decrypt(
            $encryptedData,
            self::CIPHER,
            $this->encryptionKey(),
            OPENSSL_RAW_DATA,
            $iv
        );

        if ($decrypted === false) {
            throw new \RuntimeException(
                "Falha na descriptografia: " . openssl_error_string()
            );
        }

        return $decrypted;
    }

    /**
     * Descriptografa cifra do formato antigo (IV fixo da instância, sem MAC).
     * Mantido para leitura de dados já gravados; escrita nova usa o envelope v1.
     */
    private function decryptLegacy(string $data, bool $encodedBase64): string
    {
        $dataDecoded = $encodedBase64 ? base64_decode($data, true) : $data;

        if ($dataDecoded === false) {
            throw new \RuntimeException("Base64 inválido para descriptografia");
        }

        $decrypted = openssl_decrypt(
            $dataDecoded,
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            $this->iv
        );

        if ($decrypted === false) {
            throw new \RuntimeException(
                "Falha na descriptografia: " . openssl_error_string()
            );
        }

        return $decrypted;
    }

    /**
     * Chave de cifra do envelope v1, derivada via HKDF.
     */
    private function encryptionKey(): string
    {
        return hash_hkdf(self::HASH_ALGO, $this->key, 32, self::HKDF_INFO_ENC, self::HKDF_SALT);
    }

    /**
     * Chave de MAC do envelope v1 (CBC), derivada via HKDF.
     */
    private function macKey(): string
    {
        return hash_hkdf(self::HASH_ALGO, $this->key, 32, self::HKDF_INFO_MAC, self::HKDF_SALT);
    }

    /**
     * Criptografa dados com chave única (one-time)
     * 
     * @param mixed $data Dados a serem criptografados
     * @param bool $encodeBase64 Se deve codificar em base64
     * @return array Retorna [encrypted, iv, tag]
     */
    public function encryptOneTime(mixed $data, bool $encodeBase64 = true): array
    {
        $tempIv = $this->generateIV();
        $tempKey = $this->generateIV(); // Chave aleatória
        
        $tempEncryption = new self(
            base64_encode($tempKey),
            base64_encode($tempIv),
            $this->mode
        );
        
        $encrypted = $tempEncryption->encrypt($data, $encodeBase64);
        
        return [
            'encrypted' => $encrypted,
            'iv' => $encodeBase64 ? base64_encode($tempIv) : $tempIv,
            'key' => $encodeBase64 ? base64_encode($tempKey) : $tempKey
        ];
    }

    /**
     * Descriptografa dados com chave única
     * 
     * @param string $data Dados criptografados
     * @param string $iv Vetor de inicialização
     * @param string $key Chave de criptografia
     * @param bool $encodedBase64 Se os dados estão em base64
     * @return string Dados descriptografados
     */
    public function decryptOneTime(
        string $data,
        string $iv,
        string $key,
        bool $encodedBase64 = true
    ): string {
        $tempEncryption = new self($key, $iv, $this->mode);
        return $tempEncryption->decrypt($data, $encodedBase64);
    }

    /**
     * Verifica se a criptografia está configurada corretamente
     * 
     * @return bool True se configurado corretamente
     */
    public function isConfigured(): bool
    {
        return !empty($this->key) && !empty($this->iv);
    }

    /**
     * Valida se o algoritmo de criptografia está disponível
     * 
     * @return bool True se o algoritmo está disponível
     */
    public static function isCipherAvailable(): bool
    {
        return in_array(self::CIPHER, openssl_get_cipher_methods());
    }

    /**
     * Obtém o IV atual
     * 
     * @param bool $base64 Se deve retornar em base64
     * @return string IV
     */
    public function getIV(bool $base64 = false): string
    {
        return $base64 ? base64_encode($this->iv) : $this->iv;
    }

    /**
     * Obtém a tag GCM
     * 
     * @param bool $base64 Se deve retornar em base64
     * @return string|null Tag ou null
     */
    public function getTag(bool $base64 = false): ?string
    {
        if ($this->tag === null) {
            return null;
        }
        return $base64 ? base64_encode($this->tag) : $this->tag;
    }

    /**
     * Obtém o modo atual
     * 
     * @return string Modo (CBC ou GCM)
     */
    public function getMode(): string
    {
        return $this->mode;
    }

    /**
     * Altera o modo de operação
     * 
     * @param string $mode CBC ou GCM
     * @return self
     */
    public function setMode(string $mode): self
    {
        $mode = strtoupper($mode);
        if (in_array($mode, ['CBC', 'GCM'])) {
            $this->mode = $mode;
        }
        return $this;
    }

    /**
     * Gera par de chave e IV aleatórios
     * 
     * @param bool $base64 Se deve retornar em base64
     * @return array ['key' => string, 'iv' => string]
     */
    public static function generateKeyPair(bool $base64 = false): array
    {
        $key = openssl_random_pseudo_bytes(32);
        $iv = openssl_random_pseudo_bytes(openssl_cipher_iv_length(self::CIPHER));
        
        return [
            'key' => $base64 ? base64_encode($key) : $key,
            'iv' => $base64 ? base64_encode($iv) : $iv
        ];
    }

    /**
     * Criptografa dados e retorna em formato JSON com metadados
     * 
     * @param mixed $data Dados a serem criptografados
     * @param bool $encodeBase64 Se deve codificar em base64
     * @return string JSON com dados criptografados
     */
    public function encryptToJson(mixed $data, bool $encodeBase64 = true): string
    {
        $encrypted = $this->encrypt($data, $encodeBase64);
        
        $result = [
            'data' => $encrypted,
            'iv' => $this->getIV($encodeBase64),
            'mode' => $this->mode
        ];

        if ($this->mode === 'GCM' && $this->tag !== null) {
            $result['tag'] = $this->getTag($encodeBase64);
        }

        return json_encode($result);
    }

    /**
     * Descriptografa dados a partir de JSON
     * 
     * @param string $json JSON com dados criptografados
     * @param bool $encodedBase64 Se os dados estão em base64
     * @return string Dados descriptografados
     */
    public function decryptFromJson(string $json, bool $encodedBase64 = true): string
    {
        $data = json_decode($json, true);

        if (!is_array($data) || !isset($data['data'])) {
            throw new \RuntimeException("JSON inválido para descriptografia");
        }

        // Envelope v1 é autocontido (IV dentro do payload): dispensa o IV do JSON.
        if (is_string($data['data']) && str_starts_with($data['data'], self::ENVELOPE_PREFIX)) {
            return $this->decrypt($data['data'], $encodedBase64);
        }

        if (!isset($data['iv'])) {
            throw new \RuntimeException("JSON inválido para descriptografia");
        }

        // O IV foi gravado em base64: decodifica antes de reconstruir a instância.
        $iv = $encodedBase64 ? base64_decode((string) $data['iv'], true) : (string) $data['iv'];
        if ($iv === false || $iv === '') {
            throw new \RuntimeException("IV inválido no JSON para descriptografia");
        }

        $tempEncryption = new self(
            $this->key,
            $iv,
            (string) ($data['mode'] ?? 'CBC')
        );

        return $tempEncryption->decrypt((string) $data['data'], $encodedBase64);
    }

    /**
     * Verifica se os dados estão criptografados.
     *
     * Reconhece o envelope v1 pelo prefixo; para o formato legado mantém
     * a heurística de base64 (não usar para decisões de segurança).
     *
     * @param string $data Dados a verificar
     * @return bool True se parece criptografado
     */
    public static function isEncrypted(string $data): bool
    {
        if (str_starts_with($data, self::ENVELOPE_PREFIX)) {
            return true;
        }

        // Verifica se é base64 válido
        if (!Validator::isValidBase64($data)) {
            return false;
        }

        // Decodifica e verifica se parece binário
        $decoded = base64_decode($data, true);
        if ($decoded === false || strlen($decoded) < 16) {
            return false;
        }

        // Verifica se tem caracteres não imprimíveis
        $printable = preg_match('/[[:print:]]/', $decoded);
        return $printable === 0 || $printable === false;
    }
}