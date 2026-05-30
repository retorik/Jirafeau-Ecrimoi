<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension.
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as
 *  published by the Free Software Foundation, either version 3 of the
 *  License, or (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * Minimal SMTP client (no external dependency).
 *
 * Speaks just enough SMTP to authenticate (AUTH LOGIN) and send a multipart
 * (text + HTML) message over none / TLS / STARTTLS / SSL. Configuration comes
 * entirely from JirafeauSettings (web UI), never from .env.
 */
class JirafeauMailer
{
    /** @var string last error message (for the admin "test" feature & logs). */
    public static $lastError = '';

    /** True if SMTP sending is enabled and minimally configured. */
    public static function isEnabled()
    {
        try {
            return (bool) JirafeauSettings::get('smtp_enabled')
                && JirafeauSettings::get('smtp_host') !== ''
                && JirafeauSettings::get('smtp_from_email') !== '';
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Renders the configured template, substituting {{variables}}.
     */
    public static function render($template, array $vars)
    {
        foreach ($vars as $k => $v) {
            $template = str_replace('{{' . $k . '}}', $v, $template);
        }
        return $template;
    }

    /**
     * Default text/HTML bodies when no template is configured.
     */
    public static function defaultTextTemplate()
    {
        return "Bonjour,\n\n"
            . "Un fichier vous est partagé : {{file_name}}\n"
            . "Lien de téléchargement : {{download_link}}\n"
            . "Disponible jusqu'au : {{expire_date}}\n"
            . "{{access_password}}\n"
            . "{{custom_message}}\n\n"
            . "Envoyé via {{sender_email}}";
    }

    public static function defaultHtmlTemplate()
    {
        return "<p>Bonjour,</p>"
            . "<p>Un fichier vous est partagé : <strong>{{file_name}}</strong></p>"
            . "<p><a href=\"{{download_link}}\">{{download_link}}</a></p>"
            . "<p>Disponible jusqu'au : {{expire_date}}</p>"
            . "<p>{{access_password}}</p>"
            . "<p>{{custom_message}}</p>"
            . "<hr><p style=\"color:#888\">Envoyé via {{sender_email}}</p>";
    }

    /**
     * Sends a message. Returns true on success, false on failure
     * (self::$lastError holds the reason).
     *
     * @param array  $to       list of recipient e-mail addresses
     * @param string $subject
     * @param string $textBody
     * @param string $htmlBody optional; if empty, a text-only mail is sent
     */
    public static function send(array $to, $subject, $textBody, $htmlBody = '')
    {
        self::$lastError = '';

        $host = JirafeauSettings::get('smtp_host');
        $port = (int) JirafeauSettings::get('smtp_port');
        $security = JirafeauSettings::get('smtp_security'); // none|tls|starttls|ssl
        $username = JirafeauSettings::get('smtp_username');
        $password = JirafeauSettings::get('smtp_password'); // decrypted
        $fromEmail = JirafeauSettings::get('smtp_from_email');
        $fromName = JirafeauSettings::get('smtp_from_name');

        $to = array_values(array_filter(array_map('trim', $to), function ($a) {
            return filter_var($a, FILTER_VALIDATE_EMAIL) !== false;
        }));
        if (empty($to)) {
            self::$lastError = 'Aucun destinataire valide.';
            return false;
        }
        if ($host === '' || $fromEmail === '') {
            self::$lastError = 'Configuration SMTP incomplète.';
            return false;
        }

        // Implicit TLS (SMTPS, usually port 465) for both "ssl" and "tls".
        // STARTTLS (usually port 587) is handled after the greeting.
        $implicitTls = ($security === 'ssl' || $security === 'tls');
        $transport = $implicitTls ? 'ssl://' : '';
        $errno = 0;
        $errstr = '';
        $ctx = stream_context_create(array('ssl' => array(
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        )));
        $fp = @stream_socket_client(
            $transport . $host . ':' . $port,
            $errno,
            $errstr,
            15,
            STREAM_CLIENT_CONNECT,
            $ctx
        );
        if (!$fp) {
            self::$lastError = 'Connexion SMTP impossible : ' . $errstr . ' (' . $errno . ')';
            return false;
        }
        stream_set_timeout($fp, 15);

        try {
            self::expect($fp, 220);

            $ehloHost = isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : 'localhost';
            self::cmd($fp, 'EHLO ' . $ehloHost, 250);

            if ($security === 'starttls') {
                self::cmd($fp, 'STARTTLS', 220);
                $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                    $crypto |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                }
                if (!stream_socket_enable_crypto($fp, true, $crypto)) {
                    throw new RuntimeException('Échec de la négociation TLS (STARTTLS).');
                }
                self::cmd($fp, 'EHLO ' . $ehloHost, 250);
            }

            if ($username !== '') {
                self::cmd($fp, 'AUTH LOGIN', 334);
                self::cmd($fp, base64_encode($username), 334);
                self::cmd($fp, base64_encode($password), 235);
            }

            self::cmd($fp, 'MAIL FROM:<' . $fromEmail . '>', 250);
            foreach ($to as $rcpt) {
                self::cmd($fp, 'RCPT TO:<' . $rcpt . '>', array(250, 251));
            }
            self::cmd($fp, 'DATA', 354);

            $message = self::buildMessage($to, $fromEmail, $fromName, $subject, $textBody, $htmlBody);
            // Dot-stuffing for lines starting with a dot.
            $message = preg_replace('/^\./m', '..', $message);
            fwrite($fp, $message . "\r\n.\r\n");
            self::expect($fp, 250);

            self::cmd($fp, 'QUIT', array(221, 250));
            fclose($fp);
            return true;
        } catch (Exception $e) {
            self::$lastError = $e->getMessage();
            @fclose($fp);
            return false;
        }
    }

    private static function buildMessage($to, $fromEmail, $fromName, $subject, $textBody, $htmlBody)
    {
        $headers = array();
        $fromHeader = $fromName !== ''
            ? self::encodeHeader($fromName) . ' <' . $fromEmail . '>'
            : $fromEmail;
        $headers[] = 'From: ' . $fromHeader;
        $headers[] = 'To: ' . implode(', ', $to);
        $headers[] = 'Subject: ' . self::encodeHeader($subject);
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Date: ' . date('r');

        if ($htmlBody !== '') {
            $boundary = 'jrf_' . bin2hex(random_bytes(8));
            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
            $body  = '--' . $boundary . "\r\n";
            $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
            $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
            $body .= chunk_split(base64_encode($textBody)) . "\r\n";
            $body .= '--' . $boundary . "\r\n";
            $body .= "Content-Type: text/html; charset=UTF-8\r\n";
            $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
            $body .= chunk_split(base64_encode($htmlBody)) . "\r\n";
            $body .= '--' . $boundary . "--\r\n";
        } else {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: base64';
            $body = chunk_split(base64_encode($textBody));
        }

        return implode("\r\n", $headers) . "\r\n\r\n" . $body;
    }

    private static function encodeHeader($value)
    {
        if (preg_match('/[^\x20-\x7e]/', $value)) {
            return '=?UTF-8?B?' . base64_encode($value) . '?=';
        }
        return $value;
    }

    /* ---- low-level SMTP dialogue ---- */

    private static function cmd($fp, $command, $expected)
    {
        fwrite($fp, $command . "\r\n");
        self::expect($fp, $expected);
    }

    private static function expect($fp, $expected)
    {
        $expected = (array) $expected;
        $response = '';
        // Read (possibly multi-line) reply.
        while (($line = fgets($fp, 515)) !== false) {
            $response .= $line;
            // A space at position 4 marks the last line ("250 OK"), a dash continues.
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        if (trim($response) === '') {
            throw new RuntimeException(
                'Pas de réponse du serveur SMTP. Vérifiez l\'hôte, le port et le type de sécurité '
                . '(SSL/TLS implicite généralement sur le port 465 ; STARTTLS sur le port 587).'
            );
        }
        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $expected, true)) {
            throw new RuntimeException('Réponse SMTP inattendue : ' . trim($response));
        }
        return $response;
    }
}
