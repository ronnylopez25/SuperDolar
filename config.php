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

    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('PHPMailer no está instalado en el servidor.');
    }
    require_once $autoload;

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

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = 'smtp.gmail.com';
    $mail->SMTPAuth = true;
    $mail->Username = $smtp['username'];
    $mail->Password = $smtp['password'];
    $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = 587;
    $mail->Timeout = 10;
    $mail->CharSet = 'UTF-8';
    $mail->setFrom($smtp['username'], 'SuperDolar');
    $mail->addAddress($recipient);
    $mail->isHTML(true);
    $mail->Subject = 'Tu código de verificación de SuperDolar';
    $mail->Body = $html;
    $mail->AltBody = 'Tu código de verificación de SuperDolar es: ' . $code
        . '. Este código expira en 10 minutos.';

    if (!$mail->send()) {
        throw new RuntimeException('No se pudo enviar el correo de verificación por SMTP.');
    }
}
