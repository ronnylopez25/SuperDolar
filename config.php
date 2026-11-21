<?php
declare(strict_types=1);

define('SUPERDOLAR_ADMIN_USERNAME', getenv('SUPERDOLAR_ADMIN_USERNAME') ?: 'admin');
define('SUPERDOLAR_ADMIN_PASSWORD', getenv('SUPERDOLAR_ADMIN_PASSWORD') ?: '');

function superdolar_resend_config(): array
{
    $apiKey = getenv('RESEND_API_KEY');
    if (!is_string($apiKey) || trim($apiKey) === '') {
        $envApiKey = $_ENV['RESEND_API_KEY'] ?? null;
        $apiKey = is_string($envApiKey) ? $envApiKey : '';
    }

    $fromEmail = getenv('RESEND_FROM_EMAIL');
    if (!is_string($fromEmail) || trim($fromEmail) === '') {
        $envFromEmail = $_ENV['RESEND_FROM_EMAIL'] ?? null;
        $fromEmail = is_string($envFromEmail) ? $envFromEmail : '';
    }

    return [
        'api_key' => trim($apiKey),
        'from_email' => trim($fromEmail),
    ];
}

function superdolar_send_verification_email(string $recipient, string $code): void
{
    $resend = superdolar_resend_config();
    if ($resend['api_key'] === '') {
        throw new RuntimeException('Falta la variable de entorno RESEND_API_KEY.');
    }
    if ($resend['from_email'] === '' || !filter_var($resend['from_email'], FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Configura RESEND_FROM_EMAIL con un remitente verificado en Resend.');
    }
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('El destinatario no contiene un correo electrónico válido.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('La extensión cURL de PHP no está habilitada en el servidor.');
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
    $payload = json_encode([
        'from' => 'SuperDolar <' . $resend['from_email'] . '>',
        'to' => [$recipient],
        'reply_to' => $resend['from_email'],
        'subject' => 'Tu código de verificación de SuperDolar',
        'html' => $html,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        throw new RuntimeException('No se pudo preparar el correo para el servicio de envío.');
    }

    $curl = curl_init('https://api.resend.com/emails');
    if ($curl === false) {
        throw new RuntimeException('No se pudo inicializar cURL para el envío de correo.');
    }

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $resend['api_key'],
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $responseBody = curl_exec($curl);
    $curlError = curl_error($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($responseBody === false) {
        throw new RuntimeException(
            'No se pudo conectar con Resend: ' . ($curlError !== '' ? $curlError : 'error de red cURL.')
        );
    }
    if ($httpStatus < 200 || $httpStatus >= 300) {
        $response = json_decode($responseBody, true);
        $detail = is_array($response)
            ? (string) ($response['message'] ?? $response['name'] ?? $responseBody)
            : $responseBody;
        throw new RuntimeException('Resend respondió HTTP ' . $httpStatus . ': ' . $detail);
    }
}
