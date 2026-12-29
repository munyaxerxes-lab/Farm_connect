<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function send_otp_email(string $to,string $name,string $otp): bool {
    $autoload = BASE_PATH.'/vendor/autoload.php';
    if (!is_file($autoload)) throw new RuntimeException('PHPMailer is missing. Run composer install.');
    require_once $autoload;
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host = env_value('MAIL_HOST','smtp.gmail.com');
        $mail->SMTPAuth = true;
        $mail->Username = env_value('MAIL_USERNAME','');
        $mail->Password = env_value('MAIL_PASSWORD','');
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = (int)env_value('MAIL_PORT','587');
        $mail->CharSet = 'UTF-8';
        $mail->setFrom(env_value('MAIL_FROM_ADDRESS',env_value('MAIL_USERNAME','')), env_value('MAIL_FROM_NAME','FarmConnect'));
        $mail->addAddress($to,$name);
        $mail->isHTML(true);
        $mail->Subject = 'Your FarmConnect security code';
        $mail->Body = '<div style="font-family:Arial,sans-serif;max-width:520px;margin:auto;padding:24px"><h2 style="color:#176b43">FarmConnect</h2><p>Hello '.htmlspecialchars($name,ENT_QUOTES,'UTF-8').',</p><p>Your email verification code is:</p><div style="font-size:32px;font-weight:bold;letter-spacing:8px;color:#176b43">'.$otp.'</div><p>This code expires in 5 minutes and can only be used once.</p><p>If you did not request this code, ignore this email.</p></div>';
        $mail->AltBody = "Your FarmConnect security code is $otp. It expires in 5 minutes.";
        $mail->send();
        return true;
    } catch (Exception $e) {
        error_log('FarmConnect mail error: '.$mail->ErrorInfo);
        return false;
    }
}
