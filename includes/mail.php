<?php
declare(strict_types=1);

/** Plain-text email through PHP mail(). Returns false when the server could not take it. */
function send_platform_mail(string $to, string $subject, string $body): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $from = (string) platform_setting('support_email', '');
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $from = 'no-reply@' . (parse_url(APP_URL, PHP_URL_HOST) ?: 'localhost');
    }
    $clean = function (string $value): string {
        return trim(preg_replace('/[\r\n]+/', ' ', $value) ?? '');
    };

    $headers = 'From: ' . $clean(platform_saas_name()) . ' <' . $from . ">\r\n" . 'Content-Type: text/plain; charset=UTF-8';
    $sent = @mail($to, $clean($subject), $body, $headers);
    if (!$sent) {
        error_log('Email could not be sent. Check the mail settings of this server.');
    }

    return $sent;
}
