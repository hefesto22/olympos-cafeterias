<?php

/*
 * ═══════════════════════════════════════════════════════════════════════════
 *  Firma de las actualizaciones de Olympo POS (5-dic-2026). Ed25519 (sodium).
 *
 *  En la Mac (lo llama publicar.sh):
 *      php firma.php generar LLAVE_SECRETA LLAVE_PUBLICA   ← una sola vez
 *      php firma.php firmar  LLAVE_SECRETA VERSION SHA256  ← imprime la firma
 *      php firma.php publica LLAVE_SECRETA                 ← imprime la pública
 *
 *  En la tienda (lo llama actualizador.ps1, con el PHP de C:\olympo\php):
 *      php firma.php verificar LLAVE_PUBLICA VERSION SHA256 FIRMA
 *          → código 0 = firma buena; 1 = mala; 2 = mal llamado
 *
 *  Lo firmado es la versión Y el SHA-256 del zip: no se puede cambiar el
 *  paquete (el hash ya no cuadra) ni presentar uno viejo como nuevo (la
 *  versión está dentro de la firma). La llave secreta vive solo en la Mac
 *  de Mauricio; si alguien entra al VPS, puede subir un zip pero no firmarlo.
 * ═══════════════════════════════════════════════════════════════════════════
 */

declare(strict_types=1);

const PATRON_VERSION = '/^\d{4}-\d{2}-\d{2}_\d{4}$/';
const PATRON_SHA256 = '/^[0-9a-f]{64}$/';

function salir(string $mensaje, int $codigo): never
{
    fwrite($codigo === 0 ? STDOUT : STDERR, $mensaje.PHP_EOL);
    exit($codigo);
}

function mensaje(string $version, string $sha256): string
{
    if (preg_match(PATRON_VERSION, $version) !== 1) {
        salir("Versión inválida: {$version}", 2);
    }

    if (preg_match(PATRON_SHA256, $sha256) !== 1) {
        salir("SHA-256 inválido: {$sha256}", 2);
    }

    return "olympo-pos\n{$version}\n{$sha256}\n";
}

function leerBase64(string $ruta, int $largo): string
{
    if (! is_file($ruta)) {
        salir("No existe {$ruta}", 2);
    }

    $binario = base64_decode(trim((string) file_get_contents($ruta)), true);

    if ($binario === false || strlen($binario) !== $largo) {
        salir("{$ruta} no tiene una llave válida", 2);
    }

    return $binario;
}

if (! function_exists('sodium_crypto_sign_detached')) {
    salir('A este PHP le falta la extensión sodium', 2);
}

$accion = $argv[1] ?? '';

switch ($accion) {
    case 'generar':
        [$secreta, $publica] = [$argv[2] ?? '', $argv[3] ?? ''];

        if ($secreta === '' || $publica === '') {
            salir('Uso: php firma.php generar LLAVE_SECRETA LLAVE_PUBLICA', 2);
        }

        if (file_exists($secreta)) {
            salir("Ya existe {$secreta}: no se pisa una llave de firma.", 2);
        }
        $par = sodium_crypto_sign_keypair();
        $umask = umask(0077);
        file_put_contents($secreta, base64_encode(sodium_crypto_sign_secretkey($par)).PHP_EOL);
        umask($umask);
        chmod($secreta, 0600);
        file_put_contents($publica, base64_encode(sodium_crypto_sign_publickey($par)).PHP_EOL);
        salir("Llave creada.\n  Secreta (NO va al repo): {$secreta}\n  Pública (va en el kit): {$publica}", 0);

    case 'publica':
        $secreta = leerBase64($argv[2] ?? '', SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
        salir(base64_encode(sodium_crypto_sign_publickey_from_secretkey($secreta)), 0);

    case 'firmar':
        $secreta = leerBase64($argv[2] ?? '', SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
        $texto = mensaje($argv[3] ?? '', strtolower($argv[4] ?? ''));
        salir(base64_encode(sodium_crypto_sign_detached($texto, $secreta)), 0);

    case 'verificar':
        $publica = leerBase64($argv[2] ?? '', SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        $texto = mensaje($argv[3] ?? '', strtolower($argv[4] ?? ''));
        $firma = base64_decode($argv[5] ?? '', true);

        if ($firma === false || strlen($firma) !== SODIUM_CRYPTO_SIGN_BYTES) {
            salir('FIRMA INVALIDA (formato)', 1);
        }

        if (sodium_crypto_sign_verify_detached($firma, $texto, $publica)) {
            salir('FIRMA OK', 0);
        }
        salir('FIRMA INVALIDA', 1);

    default:
        salir('Uso: php firma.php generar|publica|firmar|verificar ...', 2);
}
