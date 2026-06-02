<?php
// ============================================================
//  SmtpMailer — envoi d'emails HTML via SMTP local
// ============================================================
class SmtpMailer
{
    /** @var resource|false */
    private $sock;

    public function __construct(
        private string $host,
        private int    $port,
        private string $user,
        private string $pass,
        private string $from,
        private string $fromName
    ) {}

    /**
     * Envoie un email HTML à plusieurs destinataires.
     * @param  string[] $recipients
     * @return array    [email => message_erreur] pour les envois échoués
     */
    public function send(array $recipients, string $subject, string $html): array
    {
        $this->connect();
        $this->read(); // Bannière de bienvenue

        $this->cmd('EHLO ' . (gethostname() ?: 'portail.local'));

        if ($this->user !== '') {
            $this->cmd('AUTH LOGIN');
            $this->cmd(base64_encode($this->user));
            $r = $this->cmd(base64_encode($this->pass));
            if (!str_starts_with(trim($r), '235')) {
                $this->close();
                throw new RuntimeException('Authentification SMTP échouée : ' . trim($r));
            }
        }

        $errors = [];
        foreach ($recipients as $email) {
            $email = trim($email);
            try {
                $this->sendOne($email, $subject, $html);
            } catch (RuntimeException $e) {
                $errors[$email] = $e->getMessage();
                @fwrite($this->sock, "RSET\r\n");
                @fgets($this->sock, 256);
            }
        }

        $this->close();
        return $errors;
    }

    private function sendOne(string $to, string $subject, string $html): void
    {
        $r = $this->cmd("MAIL FROM:<{$this->from}>");
        if (!str_starts_with($r, '2')) {
            throw new RuntimeException('MAIL FROM rejeté : ' . trim($r));
        }

        $r = $this->cmd("RCPT TO:<$to>");
        if (!str_starts_with($r, '2')) {
            throw new RuntimeException('Adresse rejetée : ' . trim($r));
        }

        $r = $this->cmd('DATA');
        if (!str_starts_with($r, '354')) {
            throw new RuntimeException('DATA refusé : ' . trim($r));
        }

        fwrite($this->sock, $this->buildMsg($to, $subject, $html) . "\r\n.\r\n");

        $r = $this->read();
        if (!str_starts_with($r, '2')) {
            throw new RuntimeException('Message rejeté : ' . trim($r));
        }
    }

    private function connect(): void
    {
        $this->sock = @fsockopen($this->host, $this->port, $errno, $errstr, 8);
        if (!$this->sock) {
            throw new RuntimeException(
                "Impossible de joindre {$this->host}:{$this->port} — $errstr (code $errno)"
            );
        }
        stream_set_timeout($this->sock, 10);
    }

    private function close(): void
    {
        @fwrite($this->sock, "QUIT\r\n");
        @fclose($this->sock);
    }

    private function cmd(string $c): string
    {
        fwrite($this->sock, $c . "\r\n");
        return $this->read();
    }

    private function read(): string
    {
        $r = '';
        while (($l = fgets($this->sock, 512)) !== false) {
            $r .= $l;
            // Fin de réponse SMTP : 4ème caractère est un espace (pas un tiret)
            if (strlen($l) < 4 || $l[3] === ' ') break;
        }
        return $r;
    }

    private function buildMsg(string $to, string $subject, string $html): string
    {
        $encSubj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $encFrom = '=?UTF-8?B?' . base64_encode($this->fromName) . '?= <' . $this->from . '>';

        return implode("\r\n", [
            "From: $encFrom",
            "To: <$to>",
            "Subject: $encSubj",
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Date: ' . date('r'),
            'X-Mailer: Portail-Wipsee/' . (defined('APP_VERSION') ? APP_VERSION : '1.0'),
            '',
            rtrim(chunk_split(base64_encode($html))),
        ]);
    }
}
