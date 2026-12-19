<?php
/**
 * WebAuthn（パスキー）検証ライブラリ
 *
 * このクラスは、ブラウザから送信された WebAuthn の登録／認証データを
 * サーバ側で実際に検証するために使用する。主な検証内容は次の通り。
 *
 *  登録 (parseRegistrationCredential):
 *    - clientDataJSON の type が "webauthn.create" であること
 *    - サーバが発行・保存したチャレンジと clientData.challenge のバイナリ一致
 *    - origin が現在のホストと一致すること（開発時は http/https の差異のみ許容）
 *    - response.publicKey (SPKI DER) または attestationObject (CBOR) から
 *      ES256 (COSE EC2 / P-256) もしくは RS256 (COSE RSA) の公開鍵を取り出し、
 *      PEM 形式へ変換して openssl で読み込めること
 *    - authData から署名回数 (signCount) と credentialId を取り出すこと
 *
 *  認証 (verifyAssertion):
 *    - clientDataJSON の type が "webauthn.get" であること
 *    - チャレンジ・origin の一致
 *    - rpIdHash === sha256(WEBAUTHN_RP_ID または Host)
 *    - authData . sha256(clientDataJSON) に対する ECDSA/RSA 署名の検証
 *    - 署名回数 (signCount) の確認。後退時は警告を返し、保存値は後退させない（同期パスキー対応）
 *
 * gmp / composer / 外部ライブラリは使用しない。
 * 公開鍵の組み立ては DER を手動生成し、検証は openssl 拡張のみに依存する。
 * 失敗時は例外を外へ漏らさず、日本語のエラーメッセージを返す。
 */

final class WebAuthn
{
    /**
     * COSE EC2 (P-256) から SPKI DER を組み立てるための前置き（BIT STRING の 0x04 直前まで）。
     * AlgorithmIdentifier = ecPublicKey (1.2.840.10045.2.1) + prime256v1 (1.2.840.10045.3.1.7)。
     * コントラクト記載の hex は後半 OID が serverAuth (1.3.6.1.5.5.7.3.1) になっており誤りのため、
     * openssl が読める正しい prime256v1 OID を用いる。
     */
    private const EC2_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /** credentialId 長の妥当性上限（WebAuthn 仕様の最大 1023 バイト） */
    private const MAX_CREDENTIAL_ID_LEN = 1023;

    /** バイナリを base64url（パディングなし）へ変換する */
    public static function base64urlEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /**
     * base64url / 標準 base64 のどちらでもデコードする。
     * パディング欠落は補う。空白は無視する。不正なら null。
     */
    public static function base64urlDecode(string $s): ?string
    {
        return self::base64AnyDecode($s);
    }

    /** チャレンジ用の 32 バイト乱数（バイナリ） */
    public static function randomChallenge(): string
    {
        return random_bytes(32);
    }

    /**
     * 登録クレデンシャルの検証
     *
     * @param string $clientDataJSON base64(std/url どちらでも可)。クライアントの clientDataJSON
     * @param string $attestationOrPk base64(std/url どちらでも可)。SPKI DER または attestationObject(CBOR)
     * @param string $challengeB64   サーバ発行チャレンジ（base64url / 標準 base64 どちらでも可）
     * @return array{ok:bool,pem:?string,signCount:int,credId:string,error:string}
     */
    public static function parseRegistrationCredential(string $clientDataJSON, string $attestationOrPk, string $challengeB64): array
    {
        $error = '';
        $checked = self::checkClientData($clientDataJSON, 'webauthn.create', $challengeB64, $error);
        if ($checked === null) {
            return self::registrationFailure($error);
        }

        $signCount = 0;
        $credId    = '';
        $pem       = null;

        // 念のため PEM がそのまま渡された場合も受け付ける（契約外だが安全側）。
        if (strpos($attestationOrPk, '-----BEGIN') !== false) {
            $pub = @openssl_pkey_get_public($attestationOrPk);
            if ($pub !== false && self::isSupportedPublicKey($pub)) {
                return ['ok' => true, 'pem' => $attestationOrPk, 'signCount' => 0, 'credId' => '', 'error' => ''];
            }
            return self::registrationFailure('openssl公開鍵形式非対応');
        }

        $raw = self::base64AnyDecode($attestationOrPk);
        if ($raw === null || $raw === '') {
            return self::registrationFailure('公開鍵データを読み取れません。');
        }

        // 先に SPKI DER として解釈できるか試す（response.getPublicKey() 経路）。
        // この経路には authData が無いため、返値の credId は空・signCount は 0 になる。
        // 呼出側はクライアントの rawId / id を credential_id として保存すること。
        if (ord($raw[0]) === 0x30) {
            $spkiPem = self::derToPem($raw);
            $pub = @openssl_pkey_get_public($spkiPem);
            // サーバが検証できる鍵（P-256 EC または RSA）だけを受け付ける
            if ($pub !== false && self::isSupportedPublicKey($pub)) {
                $pem = $spkiPem;
            }
        }

        // SPKI でなければ attestationObject(CBOR) として authData から COSE 鍵を取り出す。
        if ($pem === null) {
            $attestation = self::cborDecode($raw);
            if (!is_array($attestation)) {
                return self::registrationFailure('認証データの解析に失敗しました。');
            }

            $authData = $attestation['authData'] ?? null;
            if (!is_string($authData) || strlen($authData) < 37) {
                return self::registrationFailure('認証データが不足しています。');
            }

            $flags = ord($authData[32]);
            if (($flags & 0x40) === 0) {
                return self::registrationFailure('認証器の公開鍵が含まれていません。');
            }

            $parsed = self::parseAttestedAuthData($authData);
            if ($parsed === null) {
                return self::registrationFailure('認証データが不足しています。');
            }

            if (!hash_equals(hash('sha256', self::rpId(), true), substr($authData, 0, 32))) {
                return self::registrationFailure('認証対象のホストが一致しません。');
            }
            $signCount = $parsed['signCount'];
            $credId    = self::base64urlEncode($parsed['credId']);

            $why = null;
            $pem = self::coseToPemInternal($parsed['cose'], $why);
            if ($pem === null) {
                return self::registrationFailure($why === 'rsa' ? 'RSA COSE変換は未対応です' : 'openssl公開鍵形式非対応');
            }
        }

        return ['ok' => true, 'pem' => $pem, 'signCount' => $signCount, 'credId' => $credId, 'error' => ''];
    }

    /**
     * 認証（アサーション）の署名検証
     *
     * @param string $storedKey     登録時に保存した公開鍵。PEM / base64(SPKI DER) / base64(attestationObject)
     * @param int    $storedCount   保存済み署名回数
     * @param string $challengeB64  サーバ発行チャレンジ（base64url / 標準 base64 どちらでも可）
     * @param string $clientDataJSONB64 クライアントの clientDataJSON (base64)
     * @param string $authDataB64   クライアントの authenticatorData (base64)
     * @param string $signatureB64  クライアントの signature (base64)
     * @return array{ok:bool,signCount:int,signCountWarning?:bool,error:string}
     */
    public static function verifyAssertion(string $storedKey, int $storedCount, string $challengeB64,
        string $clientDataJSONB64, string $authDataB64, string $signatureB64): array
    {
        // 旧バージョンの保存形式（base64 DER / CBOR attestationObject）もここで正規化する。
        $pem = self::normalizeStoredKey($storedKey);
        if ($pem === null) {
            return self::assertionFailure('登録済みパスキーの公開鍵が読み取れません。再登録してください。', $storedCount);
        }

        $error = '';
        $checked = self::checkClientData($clientDataJSONB64, 'webauthn.get', $challengeB64, $error);
        if ($checked === null) {
            return self::assertionFailure($error, $storedCount);
        }
        $clientDataRaw = $checked['raw'];

        $authData = self::base64AnyDecode($authDataB64);
        if ($authData === null || strlen($authData) < 37) {
            return self::assertionFailure('認証データが不足しています。', $storedCount);
        }

        $rpId = self::rpId();
        if ($rpId === '') {
            return self::assertionFailure('サーバホスト名を取得できません。', $storedCount);
        }
        if (!hash_equals(hash('sha256', $rpId, true), substr($authData, 0, 32))) {
            return self::assertionFailure('認証対象のホストが一致しません。', $storedCount);
        }

        // flags bit0 (UP): ユーザーが認証器を操作したこと
        if ((ord($authData[32]) & 0x01) === 0) {
            return self::assertionFailure('ユーザー確認が完了していません。', $storedCount);
        }
        // flags bit2 (UV): 生体認証/PIN 等。設定で必須にできる。
        if (self::requireUv() && (ord($authData[32]) & 0x04) === 0) {
            return self::assertionFailure('ユーザー確認（生体認証/PIN）が必要です。', $storedCount);
        }

        $newCount = self::readU32($authData, 33);

        $signature = self::base64AnyDecode($signatureB64);
        if ($signature === null || $signature === '') {
            return self::assertionFailure('署名データを読み取れません。', $storedCount);
        }

        $publicKey = @openssl_pkey_get_public($pem);
        if ($publicKey === false) {
            return self::assertionFailure('登録済みパスキーの公開鍵が読み取れません。再登録してください。', $storedCount);
        }

        // WebAuthn: signature の対象は authenticatorData || sha256(clientDataJSON)
        $signedData = $authData . hash('sha256', $clientDataRaw, true);
        try {
            $verified = @openssl_verify($signedData, $signature, $publicKey, OPENSSL_ALGO_SHA256);
        } catch (Throwable $e) {
            // 異常な署名長などで openssl が例外を投げても情報を漏らさない。
            $verified = false;
        }
        if ($verified !== 1) {
            return self::assertionFailure('パスキーの署名検証に失敗しました。', $storedCount);
        }

        // 署名回数（カウンタ）の検証。0 は「未記録」として扱う。
        // 同期パスキー（iCloud/Google等）では端末間でカウンタが単調増加しないことがあるため、
        // 減少は拒否せず警告として返し、保存値は後退させない（クローン検知の補助情報として監査ログに残す）。
        $signCountWarning = ($storedCount > 0 && $newCount <= $storedCount);

        return ['ok' => true, 'signCount' => max($storedCount, $newCount), 'signCountWarning' => $signCountWarning, 'error' => ''];
    }

    // ------------------------------------------------------------------
    // クライアントデータ検証
    // ------------------------------------------------------------------

    /**
     * clientDataJSON をデコードし、type / challenge / origin を検証する。
     *
     * @return array{data:array,raw:string}|null 失敗時は $error に日本語メッセージを設定
     */
    private static function checkClientData(string $clientDataB64, string $expectedType, string $challengeB64, ?string &$error): ?array
    {
        $error = '';
        $raw   = self::base64AnyDecode($clientDataB64);

        // 契約外だが、生の JSON が渡された場合の保険（base64 として不正な時のみ）。
        if ($raw === null && isset($clientDataB64[0]) && $clientDataB64[0] === '{') {
            $raw = $clientDataB64;
        }
        if ($raw === null || $raw === '') {
            $error = 'クライアントデータを読み取れません。';
            return null;
        }

        $clientData = json_decode($raw, true);
        if (!is_array($clientData)) {
            $error = 'クライアントデータの形式が不正です。';
            return null;
        }

        if (($clientData['type'] ?? null) !== $expectedType) {
            $error = $expectedType === 'webauthn.create'
                ? '登録用のクライアントデータではありません。'
                : '認証用のクライアントデータではありません。';
            return null;
        }

        $clientChallenge = $clientData['challenge'] ?? null;
        if (!is_string($clientChallenge)) {
            $error = 'チャレンジが一致しません。';
            return null;
        }
        $clientChBin = self::base64AnyDecode($clientChallenge);
        $serverChBin = self::base64AnyDecode($challengeB64);
        if ($clientChBin === null || $serverChBin === null || $clientChBin === '' || $serverChBin === ''
            || !hash_equals($serverChBin, $clientChBin)) {
            $error = 'チャレンジが一致しません。';
            return null;
        }

        $origin = $clientData['origin'] ?? null;
        if (!is_string($origin) || !self::originMatches($origin)) {
            $error = 'オリジンが一致しません。';
            return null;
        }

        return ['data' => $clientData, 'raw' => $raw];
    }

    /**
     * origin が現在のホストと一致するか。
     *
     * 通常は REQUEST_SCHEME://HTTP_HOST の完全一致のみを許可する。
     * ただし開発環境（http 配信と https origin が混在する等）で
     * スキームだけが異なる場合に限り、ホスト部分の一致をもって許可する。
     * これは「スキームの違いだけを許容する」もので、別ホストは許可しない。
     */
    private static function originMatches(string $origin): bool
    {
        // Android ネイティブ(Credential Manager)は origin を "android:apk-key-hash:<署名証明書SHA-256のbase64url>" で送ってくる。
        // 登録済みの署名証明書(includes/android_fingerprints.php。CI が android-app-links.json から生成)と一致したときだけ許可する。
        if (strncmp($origin, 'android:apk-key-hash:', 21) === 0) {
            return self::androidOriginAllowed($origin);
        }
        // 設定(WEBAUTHN_ORIGIN)があればそれと完全一致。無ければ「実際の接続スキーム + Host」と完全一致。
        // http/https の差異は、ループバック(localhost/127.0.0.1)での開発時のみ許容する。
        $configured = defined('WEBAUTHN_ORIGIN') ? (string)WEBAUTHN_ORIGIN : '';
        if ($configured !== '') {
            return strcasecmp($origin, $configured) === 0;
        }
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') {
            return false;
        }
        $expected = (isHttps() ? 'https' : 'http') . '://' . $host;
        if (strcasecmp($origin, $expected) === 0) {
            return true;
        }
        $bare = preg_replace('/:\d+$/', '', $host);
        if (in_array(strtolower((string)$bare), ['localhost', '127.0.0.1', '[::1]'], true)) {
            $originHost = self::originHost($origin);
            return $originHost !== null && strcasecmp($originHost, $host) === 0;
        }
        return false;
    }

    /** android:apk-key-hash:XXXX が、登録済みの署名証明書(SHA-256)のいずれかと一致するか。未登録なら常に拒否(fail-closed)。 */
    private static function androidOriginAllowed(string $origin): bool
    {
        if (!preg_match('/^android:apk-key-hash:([A-Za-z0-9_-]{43})$/', $origin, $m)) {
            return false;
        }
        $file = __DIR__ . '/android_fingerprints.php';
        $list = is_file($file) ? require $file : [];
        if (!is_array($list)) {
            return false;
        }
        foreach ($list as $hex) {
            $bin = @hex2bin(str_replace(':', '', (string)$hex));
            if ($bin === false || strlen($bin) !== 32) {
                continue;
            }
            $b64url = rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
            if (hash_equals($b64url, $m[1])) {
                return true;
            }
        }
        return false;
    }

    /** RP ID（設定 WEBAUTHN_RP_ID 優先、無ければ Host からポートを除いたもの）。クライアントJSにも同じ値を渡す */
    public static function rpId(): string
    {
        $configured = defined('WEBAUTHN_RP_ID') ? (string)WEBAUTHN_RP_ID : '';
        if ($configured !== '') return strtolower($configured);
        return strtolower((string)preg_replace('/(?::\d+)$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    }

    /** origin 文字列から host(:port) 部分だけを取り出す。http/https 以外は null。 */
    private static function originHost(string $origin): ?string
    {
        if (!preg_match('~^([a-z][a-z0-9+.-]*)://([^/?#]+)~i', $origin, $m)) {
            return null;
        }
        $scheme = strtolower($m[1]);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        return $m[2];
    }

    /** サーバ側でユーザー確認（UV: 生体認証/PIN）を必須にするか */
    public static function requireUv(): bool
    {
        return defined('WEBAUTHN_REQUIRE_UV') && (bool)WEBAUTHN_REQUIRE_UV;
    }

    /** サーバ側で署名検証できる公開鍵か（P-256 EC または RSA） */
    private static function isSupportedPublicKey($pubKey): bool
    {
        $det = openssl_pkey_get_details($pubKey);
        if ($det === false) {
            return false;
        }
        if ($det['type'] === OPENSSL_KEYTYPE_EC) {
            return ($det['ec']['curve_name'] ?? '') === 'prime256v1';
        }
        return $det['type'] === OPENSSL_KEYTYPE_RSA;
    }

    // ------------------------------------------------------------------
    // 保存済み公開鍵の正規化
    // ------------------------------------------------------------------

    /**
     * 保存済み公開鍵を PEM へ正規化する。
     * PEM / base64(SPKI DER) / base64(attestationObject) / 生 DER / 生 CBOR を受け付ける。
     */
    private static function normalizeStoredKey(string $storedKey): ?string
    {
        if ($storedKey === '') {
            return null;
        }

        // テキスト形式（PEM / base64）は前後の空白を除去して扱う。
        $text = trim($storedKey);
        if ($text === '') {
            return null;
        }

        if (strpos($text, '-----BEGIN') !== false) {
            return @openssl_pkey_get_public($text) === false ? null : $text;
        }

        $raw = self::base64AnyDecode($text);
        if ($raw !== null && $raw !== '') {
            $pem = self::publicKeyFromBinary($raw);
            if ($pem !== null) {
                return $pem;
            }
        }

        // base64 ではなく生バイナリ（DER / CBOR）で保存されていた旧データへの保険。
        // 末尾が偶然空白バイトの DER を壊さないよう、trim 前の文字列を優先する。
        $pem = self::publicKeyFromBinary($storedKey);
        if ($pem === null && $text !== $storedKey) {
            $pem = self::publicKeyFromBinary($text);
        }
        return $pem;
    }

    /** SPKI DER / attestationObject(CBOR) / 生 COSE 鍵から PEM を得る。 */
    private static function publicKeyFromBinary(string $raw): ?string
    {
        if ($raw === '') {
            return null;
        }

        if (strpos($raw, '-----BEGIN') !== false) {
            return @openssl_pkey_get_public($raw) === false ? null : $raw;
        }

        if (ord($raw[0]) === 0x30) {
            $pem = self::derToPem($raw);
            if (@openssl_pkey_get_public($pem) !== false) {
                return $pem;
            }
        }

        // 旧バージョンが attestationObject をそのまま保存していた場合。
        $attestation = self::cborDecode($raw);
        if (is_array($attestation)) {
            $authData = $attestation['authData'] ?? null;
            if (is_string($authData)) {
                $parsed = self::parseAttestedAuthData($authData);
                if ($parsed !== null) {
                    $pem = self::coseToPem($parsed['cose']);
                    if ($pem !== null) {
                        return $pem;
                    }
                }
            }
        }

        // 生の COSE 公開鍵が保存されていた場合の保険。
        $why = null;
        return self::coseToPemInternal($raw, $why);
    }

    // ------------------------------------------------------------------
    // authData / COSE
    // ------------------------------------------------------------------

    /**
     * 登録時の authData から signCount / credentialId / COSE 公開鍵(bytes) を取り出す。
     * flags の AT (0x40) が立っていること、credentialId 長が妥当であることを確認する。
     *
     * @return array{flags:int,signCount:int,credId:string,cose:string}|null
     */
    private static function parseAttestedAuthData(string $authData): ?array
    {
        $len = strlen($authData);
        if ($len < 55) {
            return null;
        }

        $flags = ord($authData[32]);
        if (($flags & 0x40) === 0) {
            return null;
        }

        $signCount = self::readU32($authData, 33);

        // aaguid は 37..52 の 16 バイト。credentialIdLength は 53..54 の u16。
        $credLen = self::readU16($authData, 53);
        $pos     = 55;
        if ($credLen < 1 || $credLen > self::MAX_CREDENTIAL_ID_LEN || $pos + $credLen >= $len) {
            return null;
        }

        $credId = substr($authData, $pos, $credLen);
        $pos   += $credLen;
        $cose   = substr($authData, $pos);
        if ($cose === '') {
            return null;
        }

        return ['flags' => $flags, 'signCount' => $signCount, 'credId' => $credId, 'cose' => $cose];
    }

    /** COSE 公開鍵（CBOR map）を PEM にする。失敗時は null。 */
    private static function coseToPem(string $cbor): ?string
    {
        $why = null;
        return self::coseToPemInternal($cbor, $why);
    }

    /**
     * COSE 公開鍵を PEM にする実体。
     * $why には 'cbor' / 'cose' / 'rsa' / 'alg' / 'openssl' が入る（エラーメッセージ選択用）。
     */
    private static function coseToPemInternal(string $cbor, ?string &$why = null): ?string
    {
        $cose = self::cborDecode($cbor);
        if (!is_array($cose)) {
            $why = 'cbor';
            return null;
        }

        $kty = $cose[1] ?? null; // 1: kty
        $alg = $cose[3] ?? null; // 3: alg

        // EC2 / ES256 (P-256)
        if ($kty === 2 && $alg === -7) {
            $crv = $cose[-1] ?? null; // -1: crv
            $x   = $cose[-2] ?? null; // -2: x
            $y   = $cose[-3] ?? null; // -3: y
            if ($crv !== 1 || !is_string($x) || !is_string($y)
                || strlen($x) !== 32 || strlen($y) !== 32) {
                $why = 'cose';
                return null;
            }

            $spki = hex2bin(self::EC2_SPKI_PREFIX) . "\x04" . $x . $y;
            $pem  = self::derToPem($spki);
            if (@openssl_pkey_get_public($pem) === false) {
                $why = 'openssl';
                return null;
            }
            return $pem;
        }

        // RSA / RS256
        if ($kty === 3 && $alg === -257) {
            $n = $cose[-1] ?? null; // -1: n
            $e = $cose[-2] ?? null; // -2: e
            if (!is_string($n) || !is_string($e)) {
                $why = 'rsa';
                return null;
            }

            $n = ltrim($n, "\x00");
            $e = ltrim($e, "\x00");
            if ($n === '' || $e === '') {
                $why = 'rsa';
                return null;
            }

            // RSAPublicKey ::= SEQUENCE { modulus INTEGER, publicExponent INTEGER }
            $rsaPublicKey = self::derSequence(self::derInteger($n) . self::derInteger($e));

            // AlgorithmIdentifier ::= SEQUENCE { rsaEncryption OID, NULL }
            $algorithm = hex2bin('300d06092a864886f70d0101010500');

            // subjectPublicKey BIT STRING（先頭 1 バイトは未使用ビット数 0）
            $bitString = "\x03" . self::derLength(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey;
            $spki      = self::derSequence($algorithm . $bitString);

            $pem = self::derToPem($spki);
            if (@openssl_pkey_get_public($pem) === false) {
                $why = 'rsa';
                return null;
            }
            return $pem;
        }

        $why = 'alg';
        return null;
    }

    // ------------------------------------------------------------------
    // 最小限の CBOR デコーダ（major 0..7 / 8,16,32,64bit 長）
    // ------------------------------------------------------------------

    /**
     * CBOR のルート要素をデコードする。失敗時は null。
     * 本用途では配列・マップ・整数・バイト列・テキストのみ扱う。
     * 末尾の余分なバイト（拡張データ等）は無視する。
     */
    private static function cborDecode(string $buf): mixed
    {
        try {
            $offset = 0;
            return self::cborReadEntry($buf, $offset);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * CBOR の 1 要素を読み、$offset を進める。
     * 不定長 (additional info 31) は非対応。タグは読み飛ばす。
     */
    private static function cborReadEntry(string $buf, int &$offset, int $depth = 0): mixed
    {
        if ($depth > 32) {
            throw new RuntimeException('CBOR: nesting too deep');
        }

        $len = strlen($buf);
        if ($offset < 0 || $offset >= $len) {
            throw new RuntimeException('CBOR: unexpected end of data');
        }

        $initial = ord($buf[$offset]);
        $offset++;
        $major = $initial >> 5;
        $info  = $initial & 0x1F;
        $value = 0;

        if ($info < 24) {
            $value = $info;
        } elseif ($info === 24) {
            $value = self::readUIntBE($buf, $offset, 1);
        } elseif ($info === 25) {
            $value = self::readUIntBE($buf, $offset, 2);
        } elseif ($info === 26) {
            $value = self::readUIntBE($buf, $offset, 4);
        } elseif ($info === 27) {
            $value = self::readUIntBE($buf, $offset, 8);
        } else {
            throw new RuntimeException('CBOR: indefinite length is not supported');
        }

        switch ($major) {
            case 0: // unsigned int
                return $value;

            case 1: // negative int
                return -1 - $value;

            case 2: // byte string
            case 3: // text string
                if ($value < 0 || $offset + $value > $len) {
                    throw new RuntimeException('CBOR: string length overflow');
                }
                $str     = substr($buf, $offset, $value);
                $offset += $value;
                return $str;

            case 4: // array
                if ($value < 0 || $value > 65536) {
                    throw new RuntimeException('CBOR: unreasonable array length');
                }
                $arr = [];
                for ($i = 0; $i < $value; $i++) {
                    $arr[] = self::cborReadEntry($buf, $offset, $depth + 1);
                }
                return $arr;

            case 5: // map
                if ($value < 0 || $value > 65536) {
                    throw new RuntimeException('CBOR: unreasonable map length');
                }
                $map = [];
                for ($i = 0; $i < $value; $i++) {
                    $k = self::cborReadEntry($buf, $offset, $depth + 1);
                    $v = self::cborReadEntry($buf, $offset, $depth + 1);
                    if (is_int($k) || is_string($k)) {
                        $map[$k] = $v;
                    }
                }
                return $map;

            case 6: // tag: タグ番号を捨てて中身を返す
                return self::cborReadEntry($buf, $offset, $depth + 1);

            case 7: // simple / float: 本用途では未使用
            default:
                return null;
        }
    }

    /** CBOR の符号なし整数（1..8 バイト、ビッグエンディアン）を読む。 */
    private static function readUIntBE(string $buf, int &$offset, int $bytes): int
    {
        if ($bytes < 1 || $bytes > 8) {
            throw new RuntimeException('CBOR: bad integer size');
        }
        if ($offset + $bytes > strlen($buf)) {
            throw new RuntimeException('CBOR: unexpected end of integer');
        }

        $value = 0;
        for ($i = 0; $i < $bytes; $i++) {
            $value = ($value << 8) | ord($buf[$offset + $i]);
        }
        $offset += $bytes;
        return $value;
    }

    // ------------------------------------------------------------------
    // DER / PEM
    // ------------------------------------------------------------------

    /** DER を PEM（64 文字折り返し）へ変換する。 */
    private static function derToPem(string $der, string $label = 'PUBLIC KEY'): string
    {
        return "-----BEGIN {$label}-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END {$label}-----\n";
    }

    /** DER の長さオクテットを生成する。 */
    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }

        $bytes = '';
        while ($length > 0) {
            $bytes = chr($length & 0xFF) . $bytes;
            $length >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    /** DER の TLV（タグ + 長さ + 内容）を生成する。 */
    private static function derTag(int $tag, string $body): string
    {
        return chr($tag) . self::derLength(strlen($body)) . $body;
    }

    /** 正の整数（符号なしビッグエンディアン）を DER INTEGER にする。 */
    private static function derInteger(string $unsignedBigEndian): string
    {
        $value = ltrim($unsignedBigEndian, "\x00");
        if ($value === '') {
            $value = "\x00";
        }
        if ((ord($value[0]) & 0x80) !== 0) {
            $value = "\x00" . $value;
        }
        return self::derTag(0x02, $value);
    }

    /** DER SEQUENCE を生成する。 */
    private static function derSequence(string $body): string
    {
        return self::derTag(0x30, $body);
    }

    // ------------------------------------------------------------------
    // base64 / 数値
    // ------------------------------------------------------------------

    /**
     * base64url / 標準 base64 を両方受け付けるデコーダ。
     * パディング欠落を補い、空白を除去する。不正なら null。
     */
    private static function base64AnyDecode(string $s): ?string
    {
        $s = trim($s);
        if ($s === '') {
            return '';
        }

        $s = strtr($s, '-_', '+/');
        if (preg_match('~[^A-Za-z0-9+/=\s]~', $s) === 1) {
            return null;
        }

        $s = preg_replace('/\s+/', '', $s);
        if (!is_string($s)) {
            return null;
        }

        $padded = rtrim($s, '=');
        if (strlen($s) - strlen($padded) > 2) {
            return null;
        }

        $mod = strlen($padded) % 4;
        if ($mod === 1) {
            return null;
        }
        if ($mod > 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }

        $decoded = base64_decode($padded, true);
        return $decoded === false ? null : $decoded;
    }

    /** authData 内の u16（ビッグエンディアン）を読む。 */
    private static function readU16(string $bin, int $offset): int
    {
        return (ord($bin[$offset]) << 8) | ord($bin[$offset + 1]);
    }

    /** authData 内の u32（ビッグエンディアン）を読む。 */
    private static function readU32(string $bin, int $offset): int
    {
        return ((ord($bin[$offset]) << 24)
            | (ord($bin[$offset + 1]) << 16)
            | (ord($bin[$offset + 2]) << 8)
            | ord($bin[$offset + 3])) & 0xFFFFFFFF;
    }

    // ------------------------------------------------------------------
    // エラー生成
    // ------------------------------------------------------------------

    /** @return array{ok:false,pem:null,signCount:int,credId:string,error:string} */
    private static function registrationFailure(string $error): array
    {
        return ['ok' => false, 'pem' => null, 'signCount' => 0, 'credId' => '', 'error' => $error];
    }

    /** @return array{ok:false,signCount:int,error:string} */
    private static function assertionFailure(string $error, int $signCount): array
    {
        return ['ok' => false, 'signCount' => $signCount, 'error' => $error];
    }
}
