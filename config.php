<?php
declare(strict_types=1);

define('SUPERDOLAR_ADMIN_USERNAME', getenv('SUPERDOLAR_ADMIN_USERNAME') ?: 'admin');
define('SUPERDOLAR_ADMIN_PASSWORD', getenv('SUPERDOLAR_ADMIN_PASSWORD') ?: '');

function superdolar_smtp_config(): array
{
    $username = getenv('SMTP_USER');
    if (!is_string($username) || trim($username) === '') {
        $envUsername = $_ENV['SMTP_USER'] ?? null;
        $username = is_string($envUsername) ? $envUsername : '';
    }

    $password = getenv('SMTP_PASS');
    if (!is_string($password) || trim($password) === '') {
        $envPassword = $_ENV['SMTP_PASS'] ?? null;
        $password = is_string($envPassword) ? $envPassword : '';
    }

    return [
        'username' => trim($username),
        'password' => trim($password),
    ];
}

function superdolar_smtp_write($socket, string $data): void
{
    $offset = 0;
    $length = strlen($data);
    while ($offset < $length) {
        $written = fwrite($socket, substr($data, $offset));
        if ($written === false || $written === 0) {
            throw new RuntimeException('No se pudo escribir en la conexión SMTP.');
        }
        $offset += $written;
    }
}

function superdolar_smtp_read_response($socket, array $expectedCodes): int
{
    $responseCode = null;
    do {
        $line = fgets($socket, 515);
        if ($line === false) {
            $metadata = stream_get_meta_data($socket);
            throw new RuntimeException(
                !empty($metadata['timed_out'])
                    ? 'Se agotó el tiempo de espera del servidor SMTP.'
                    : 'El servidor SMTP cerró la conexión inesperadamente.'
            );
        }
        if (!preg_match('/^([0-9]{3})([ -])/', rtrim($line, "\r\n"), $matches)) {
            throw new RuntimeException('El servidor SMTP devolvió una respuesta inválida.');
        }
        $lineCode = (int) $matches[1];
        if ($responseCode !== null && $lineCode !== $responseCode) {
            throw new RuntimeException('El servidor SMTP devolvió una respuesta inconsistente.');
        }
        $responseCode = $lineCode;
    } while ($matches[2] === '-');

    if (!in_array($responseCode, $expectedCodes, true)) {
        throw new RuntimeException('El servidor SMTP rechazó una operación (código ' . $responseCode . ').');
    }
    return $responseCode;
}

function superdolar_smtp_command($socket, string $command, array $expectedCodes): int
{
    if (strpbrk($command, "\r\n") !== false) {
        throw new RuntimeException('Se rechazó un comando SMTP inválido.');
    }
    superdolar_smtp_write($socket, $command . "\r\n");
    return superdolar_smtp_read_response($socket, $expectedCodes);
}

function superdolar_send_verification_email(string $recipient, string $code): void
{
    $smtp = superdolar_smtp_config();
    if ($smtp['username'] === '' || !filter_var($smtp['username'], FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Configura SMTP_USER con la dirección de Gmail autenticada.');
    }
    if ($smtp['password'] === '') {
        throw new RuntimeException('Falta la variable de entorno SMTP_PASS.');
    }
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('El destinatario no contiene un correo electrónico válido.');
    }
    if (strpbrk($smtp['password'], "\r\n") !== false) {
        throw new RuntimeException('SMTP_PASS contiene caracteres no válidos.');
    }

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

    $boundary = '=_SuperDolar_' . bin2hex(random_bytes(12));
    $plainText = 'Tu código de verificación de SuperDolar es: ' . $code
        . '. Este código expira en 10 minutos.';
    $headers = [
        'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
        'From: SuperDolar <' . $smtp['username'] . '>',
        'To: <' . $recipient . '>',
        'Subject: Tu código de verificación de SuperDolar',
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
    ];
    $body = '--' . $boundary . "\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($plainText), 76, "\r\n")
        . '--' . $boundary . "\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html), 76, "\r\n")
        . '--' . $boundary . "--\r\n";
    $message = implode("\r\n", $headers) . "\r\n\r\n" . $body;
    $message = preg_replace('/^\./m', '..', $message);
    if (!is_string($message)) {
        throw new RuntimeException('No se pudo preparar el mensaje de verificación.');
    }

    $socket = false;
    try {
        $context = stream_context_create([
            'ssl' => [
                'peer_name' => 'smtp.gmail.com',
                'verify_peer' => true,
                'verify_peer_name' => true,
                'SNI_enabled' => true,
            ],
        ]);
        $errorCode = 0;
        $errorMessage = '';
        $socket = @stream_socket_client(
            'tcp://smtp.gmail.com:587',
            $errorCode,
            $errorMessage,
            15,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (!is_resource($socket)) {
            throw new RuntimeException(
                'No se pudo conectar con Gmail SMTP (código ' . $errorCode . ').'
            );
        }
        stream_set_timeout($socket, 15);

        superdolar_smtp_read_response($socket, [220]);
        superdolar_smtp_command($socket, 'EHLO superdolar.local', [250]);
        superdolar_smtp_command($socket, 'STARTTLS', [220]);
        $tlsEnabled = stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if ($tlsEnabled !== true) {
            throw new RuntimeException('No se pudo establecer TLS con Gmail SMTP.');
        }

        superdolar_smtp_command($socket, 'EHLO superdolar.local', [250]);
        superdolar_smtp_command($socket, 'AUTH LOGIN', [334]);
        superdolar_smtp_command($socket, base64_encode($smtp['username']), [334]);
        superdolar_smtp_command($socket, base64_encode($smtp['password']), [235]);
        superdolar_smtp_command($socket, 'MAIL FROM:<' . $smtp['username'] . '>', [250]);
        superdolar_smtp_command($socket, 'RCPT TO:<' . $recipient . '>', [250, 251]);
        superdolar_smtp_command($socket, 'DATA', [354]);
        superdolar_smtp_write($socket, $message . ".\r\n");
        superdolar_smtp_read_response($socket, [250]);
        superdolar_smtp_command($socket, 'QUIT', [221]);
    } finally {
        if (is_resource($socket)) {
            fclose($socket);
        }
    }
}
