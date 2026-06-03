<?php
// ============================================================
//  Mailer SMTP — supporte aucun / SSL (465) / STARTTLS (587)
//  + authentification AUTH LOGIN
// ============================================================
class Mailer
{
    /** @var resource|false */
    private $sock;

    public function __construct(
        private string $host,
        private int    $port,
        private string $secure,   // 'none' | 'ssl' | 'tls'
        private string $user,
        private string $pass,
        private string $from,
        private string $fromName
    ) {}

    public function send(string $to, string $subject, string $html): void
    {
        $transport = ($this->secure === 'ssl') ? "ssl://{$this->host}" : $this->host;

        $this->sock = @stream_socket_client(
            "$transport:{$this->port}", $errno, $errstr, 10,
            STREAM_CLIENT_CONNECT,
            stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]])
        );
        if (!$this->sock) {
            throw new RuntimeException("Connexion SMTP impossible ({$this->host}:{$this->port}) — $errstr");
        }
        stream_set_timeout($this->sock, 12);
        $this->expect('220');

        $host = gethostname() ?: 'portail.local';
        $this->cmd("EHLO $host", '250');

        // STARTTLS si demandé
        if ($this->secure === 'tls') {
            $this->cmd('STARTTLS', '220');
            if (!stream_socket_enable_crypto($this->sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Échec de la négociation STARTTLS.');
            }
            $this->cmd("EHLO $host", '250');
        }

        // Authentification
        if ($this->user !== '') {
            $this->cmd('AUTH LOGIN', '334');
            $this->cmd(base64_encode($this->user), '334');
            $this->cmd(base64_encode($this->pass), '235');
        }

        $this->cmd("MAIL FROM:<{$this->from}>", '250');
        $this->cmd("RCPT TO:<$to>", '250');
        $this->cmd('DATA', '354');

        fwrite($this->sock, $this->buildMessage($to, $subject, $html) . "\r\n.\r\n");
        $this->expect('250');

        @fwrite($this->sock, "QUIT\r\n");
        @fclose($this->sock);
    }

    private function cmd(string $line, string $expect): void
    {
        fwrite($this->sock, $line . "\r\n");
        $this->expect($expect);
    }

    private function expect(string $code): void
    {
        $resp = '';
        while (($l = fgets($this->sock, 512)) !== false) {
            $resp .= $l;
            if (strlen($l) < 4 || $l[3] === ' ') break;
        }
        if (strncmp($resp, $code, strlen($code)) !== 0) {
            @fclose($this->sock);
            throw new RuntimeException('SMTP : réponse inattendue — ' . trim($resp));
        }
    }

    private function buildMessage(string $to, string $subject, string $html): string
    {
        return implode("\r\n", [
            'From: =?UTF-8?B?' . base64_encode($this->fromName) . '?= <' . $this->from . '>',
            "To: <$to>",
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Date: ' . date('r'),
            '',
            rtrim(chunk_split(base64_encode($html))),
        ]);
    }
}
