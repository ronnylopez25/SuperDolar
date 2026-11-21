<?php
declare(strict_types=1);

define('SUPERDOLAR_ADMIN_USERNAME', getenv('SUPERDOLAR_ADMIN_USERNAME') ?: 'admin');
define('SUPERDOLAR_ADMIN_PASSWORD', getenv('SUPERDOLAR_ADMIN_PASSWORD') ?: '');

function superdolar_env_value(string $name): string
{
    $value = getenv($name);
    if (!is_string($value) || trim($value) === '') {
        $envValue = $_ENV[$name] ?? null;
        $value = is_string($envValue) ? $envValue : '';
    }

    return trim($value);
}

function superdolar_email_api_config(): array
{
    return [
        'api_key' => superdolar_env_value('BREVO_API_KEY'),
        'sender_email' => superdolar_env_value('BREVO_SENDER_EMAIL'),
        'sender_name' => superdolar_env_value('BREVO_SENDER_NAME') ?: 'SuperDolar',
    ];
}

function superdolar_send_verification_email(string $recipient, string $code): void
{
    $emailConfig = superdolar_email_api_config();
    if ($emailConfig['api_key'] === '') {
        throw new RuntimeException('Falta la variable de entorno BREVO_API_KEY.');
    }
    if (strpbrk($emailConfig['api_key'], "\r\n") !== false) {
        throw new RuntimeException('BREVO_API_KEY contiene caracteres no válidos.');
    }
    if (!filter_var($emailConfig['sender_email'], FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Configura BREVO_SENDER_EMAIL con un remitente verificado.');
    }
    if (strpbrk($emailConfig['sender_name'], "\r\n") !== false) {
        throw new RuntimeException('BREVO_SENDER_NAME contiene caracteres no válidos.');
    }
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('El destinatario no contiene un correo electrónico válido.');
    }
    if (preg_match('/^[0-9]{6}$/', $code) !== 1) {
        throw new RuntimeException('El código de verificación debe contener 6 dígitos.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('La extensión PHP cURL no está instalada.');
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

    $payload = [
        'sender' => [
            'name' => $emailConfig['sender_name'],
            'email' => $emailConfig['sender_email'],
        ],
        'to' => [
            ['email' => $recipient],
        ],
        'subject' => 'Tu código de verificación de SuperDolar',
        'htmlContent' => $html,
        'textContent' => 'Tu código de verificación de SuperDolar es: ' . $code
            . '. Este código expira en 10 minutos.',
    ];
    $requestBody = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    );

    $curl = curl_init('https://api.brevo.com/v3/smtp/email');
    if ($curl === false) {
        throw new RuntimeException('No se pudo iniciar la petición a Brevo.');
    }

    try {
        $configured = curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $requestBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'api-key: ' . $emailConfig['api_key'],
                'content-type: application/json',
            ],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if (!$configured) {
            throw new RuntimeException('No se pudo configurar la petición a Brevo.');
        }

        $response = curl_exec($curl);
        if (!is_string($response)) {
            throw new RuntimeException('Falló la petición HTTP a Brevo: ' . curl_error($curl));
        }

        $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if ($httpStatus < 200 || $httpStatus >= 300) {
            throw new RuntimeException('Brevo rechazó el envío (HTTP ' . $httpStatus . ').');
        }
    } finally {
        curl_close($curl);
    }
}
