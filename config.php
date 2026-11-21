<?php
declare(strict_types=1);

define('SUPERDOLAR_ADMIN_USERNAME', getenv('SUPERDOLAR_ADMIN_USERNAME') ?: 'admin');
define('SUPERDOLAR_ADMIN_PASSWORD', getenv('SUPERDOLAR_ADMIN_PASSWORD') ?: '');

function superdolar_smtp_config(): array
{
    $user = getenv('SMTP_USER');
    if (!is_string($user) || trim($user) === '') {
        $envUser = $_ENV['SMTP_USER'] ?? null;
        $user = is_string($envUser) ? $envUser : '';
    }

    $pass = getenv('SMTP_PASS');
    if (!is_string($pass) || trim($pass) === '') {
        $envPass = $_ENV['SMTP_PASS'] ?? null;
        $pass = is_string($envPass) ? $envPass : '';
    }

    $port = getenv('SMTP_PORT');
    if (!is_string($port) || trim($port) === '') {
        $envPort = $_ENV['SMTP_PORT'] ?? null;
        $port = is_string($envPort) ? $envPort : '587';
    }

    return [
        'user' => trim($user),
        'pass' => preg_replace('/\s+/', '', $pass) ?? '',
        'port' => (int) trim((string) $port),
    ];
}

function superdolar_smtp_read_line($socket): string
{
    $line = fgets($socket, 2048);
    if ($line === false) {
        throw new RuntimeException('No se recibió respuesta del servidor SMTP.');
    }
    return rtrim($line, "\r\n");
}

function superdolar_smtp_exchange($socket, string $command = '', ?array &$response = null): string
{
    if ($command !== '') {
        if (fwrite($socket, $command . "\r\n") === false) {
            throw new RuntimeException('No se pudo enviar datos al servidor SMTP.');
        }
    }

    $lines = [];
    do {
        $line = superdolar_smtp_read_line($socket);
        $lines[] = $line;
    } while (preg_match('/^[0-9]{3}-/', $line) === 1);

    $response = $lines;
    $reply = implode(' | ', $lines);
    $code = (int) substr($reply, 0, 3);
    if ($code < 200 || $code >= 400) {
        throw new RuntimeException($reply !== '' ? $reply : 'El servidor SMTP rechazó la operación.');
    }
    return $reply;
}

function superdolar_send_verification_email(string $recipient, string $code): string
{
    $smtp = superdolar_smtp_config();
    if ($smtp['user'] === '') {
        throw new RuntimeException('Falta la variable de entorno SMTP_USER.');
    }
    if ($smtp['pass'] === '') {
        throw new RuntimeException('Falta la variable de entorno SMTP_PASS.');
    }
    if (!filter_var($smtp['user'], FILTER_VALIDATE_EMAIL) || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('SMTP_USER o el destinatario no contiene un correo electrónico válido.');
    }

    $port = in_array($smtp['port'], [465, 587], true) ? $smtp['port'] : 587;
    $host = $port === 465 ? 'ssl://smtp.gmail.com' : 'smtp.gmail.com';
    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ],
    ]);

    $socket = @stream_socket_client(
        $host . ':' . $port,
        $errorNumber,
        $errorMessage,
        20,
        STREAM_CLIENT_CONNECT,
        $context
    );
    if (!$socket) {
        throw new RuntimeException(
            'Conexión SMTP fallida: ' . trim($errorMessage . ($errorNumber ? ' (' . $errorNumber . ')' : ''))
        );
    }

    stream_set_timeout($socket, 20);

    try {
        superdolar_smtp_exchange($socket, '');
        superdolar_smtp_exchange($socket, 'EHLO superdolar.local');

        if ($port === 587) {
            superdolar_smtp_exchange($socket, 'STARTTLS');
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('STARTTLS falló: el servidor SMTP no pudo establecer una conexión TLS.');
            }
            superdolar_smtp_exchange($socket, 'EHLO superdolar.local');
        }

        superdolar_smtp_exchange($socket, 'AUTH LOGIN');
        superdolar_smtp_exchange($socket, base64_encode($smtp['user']));
        superdolar_smtp_exchange($socket, base64_encode($smtp['pass']));
        superdolar_smtp_exchange($socket, 'MAIL FROM:<' . $smtp['user'] . '>');
        superdolar_smtp_exchange($socket, 'RCPT TO:<' . $recipient . '>');
        superdolar_smtp_exchange($socket, 'DATA');

        $recipientHeader = str_replace(["\r", "\n"], '', $recipient);
        $subject = '=?UTF-8?B?' . base64_encode('Tu código de verificación de SuperDolar') . '?=';
        $htmlCode = htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!doctype html><html lang="es"><head><meta charset="UTF-8"></head>'
            . '<body style="margin:0;background:#0a0a0a;font-family:Arial,sans-serif;color:#171717">'
            . '<div style="max-width:560px;margin:32px auto;background:#ffffff;border-radius:16px;overflow:hidden">'
            . '<div style="padding:24px;background:#101010;color:#ffffff;font-size:20px;font-weight:bold">'
            . '<span style="color:#00e676">Super</span>Dolar</div>'
            . '<div style="padding:32px;text-align:center">'
            . '<p style="margin-top:0;color:#4b5563">Tu código de verificación es:</p>'
            . '<div style="margin:18px auto;padding:18px 12px;border-radius:12px;background:#edfdf4;'
            . 'border:1px solid #a7f3d0;color:#064e3b;font-size:34px;font-weight:bold;letter-spacing:10px">'
            . $htmlCode . '</div>'
            . '<p style="color:#6b7280;margin-bottom:0">Este código expira en 10 minutos.</p>'
            . '</div></div></body></html>';

        $headers = [
            'From: SuperDolar <' . $smtp['user'] . '>',
            'To: <' . $recipientHeader . '>',
            'Reply-To: ' . $smtp['user'],
            'Subject: ' . $subject,
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
        $message = implode("\r\n", $headers) . "\r\n\r\n"
            . rtrim(chunk_split(base64_encode($html), 76, "\r\n"));
        $message = str_replace("\n.", "\n..", $message);

        superdolar_smtp_exchange($socket, $message . "\r\n.");
        superdolar_smtp_exchange($socket, 'QUIT');
        fclose($socket);
        return '';
    } catch (Throwable $exception) {
        @fwrite($socket, "QUIT\r\n");
        @fclose($socket);
        throw $exception;
    }
}
