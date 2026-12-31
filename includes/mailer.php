<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/../vendor/autoload.php';

function sendInvestProEmail($recipient, $subject, $htmlBody, $plainBody = '')
{
    $config = require __DIR__ . '/mail-config.php';

    $mail = new PHPMailer(true);

    try {

        $mail->isSMTP();

        $mail->Host = $config['host'];
        $mail->SMTPAuth = true;

        $mail->Username = $config['username'];
        $mail->Password = $config['password'];

        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        $mail->Port = 465;

        $mail->setFrom(
            $config['from_email'],
            $config['from_name']
        );

        $mail->addAddress($recipient);

        $mail->isHTML(true);

        $mail->Subject = $subject;
        $mail->Body = $htmlBody;

        $mail->AltBody = $plainBody ?: strip_tags($htmlBody);

        $mail->send();

        return true;
    } catch (Exception $e) {

        error_log("InvestPro email error: " . $mail->ErrorInfo);

        return false;
    }
}
