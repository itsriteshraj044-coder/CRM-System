<?php
declare(strict_types=1);

namespace App\Services\Comm;

/**
 * Dependency-free SMTP client (SSL/465, STARTTLS/587 or plain), AUTH LOGIN/PLAIN,
 * multipart/alternative HTML + text bodies. Works on Hostinger SMTP (smtp.hostinger.com).
 */
final class SmtpClient
{
    /** @var resource|null */
    private $socket = null;
    private array $transcript = [];

    public function __construct(
        private string $host,
        private int $port,
        private string $encryption, // ssl | tls | none
        private string $username,
        private string $password,
        private int $timeout = 20,
        private bool $publicOnly = false, // tenant-supplied servers: only public IPs and standard SMTP ports
    ) {
    }

    /** Ports a tenant-configured SMTP server may use. */
    public const PUBLIC_PORTS = [25, 465, 587, 2525];

    /**
     * Resolves a tenant-supplied SMTP host and refuses private / internal targets, so the "Test connection"
     * button cannot be used to scan the hosting server's internal network. Returns the IP to connect to.
     */
    public static function publicAddress(string $host, int $port): string
    {
        if (!in_array($port, self::PUBLIC_PORTS, true)) {
            throw new \RuntimeException('SMTP port must be one of ' . implode(', ', self::PUBLIC_PORTS) . '.');
        }
        $host = strtolower(trim($host));
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (!$ips) {
            throw new \RuntimeException("SMTP host $host does not resolve.");
        }
        foreach ($ips as $ip) {
            if (!\App\Core\Http::isPublicIp($ip)) {
                throw new \RuntimeException('SMTP host must be a public mail server.');
            }
        }
        return $ips[0];
    }

    /** @throws \RuntimeException on any SMTP failure */
    public function send(string $fromEmail, string $fromName, string $to, string $subject, string $html, ?string $text = null, ?string $replyTo = null): string
    {
        $text ??= trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>|<\/p>/i', "\n", $html)), ENT_QUOTES));
        $this->connect();
        try {
            $this->cmd('MAIL FROM:<' . $fromEmail . '>', [250]);
            $this->cmd('RCPT TO:<' . $to . '>', [250, 251]);
            $this->cmd('DATA', [354]);
            $messageId = sprintf('<%s@%s>', bin2hex(random_bytes(12)), substr(strrchr($fromEmail, '@') ?: '@localhost', 1));
            $boundary = 'b' . bin2hex(random_bytes(12));
            $headers = [
                'Date: ' . date('r'),
                'From: ' . $this->encodeHeader($fromName) . ' <' . $fromEmail . '>',
                'To: <' . $to . '>',
                'Subject: ' . $this->encodeHeader($subject),
                'Message-ID: ' . $messageId,
                'MIME-Version: 1.0',
                'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            ];
            if ($replyTo) {
                $headers[] = 'Reply-To: <' . $replyTo . '>';
            }
            $body = implode("\r\n", $headers) . "\r\n\r\n"
                . "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($text)) . "\r\n"
                . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($html)) . "\r\n"
                . "--$boundary--\r\n";
            // dot-stuffing
            $body = preg_replace('/^\./m', '..', $body);
            fwrite($this->socket, $body . "\r\n.\r\n");
            $this->expect([250]);
            $this->cmd('QUIT', [221]);
            return $messageId;
        } finally {
            $this->close();
        }
    }

    /** Connect + authenticate only (used by the "Test connection" button). */
    public function test(): void
    {
        $this->connect();
        $this->cmd('QUIT', [221]);
        $this->close();
    }

    private function connect(): void
    {
        $target = $this->host;
        if ($this->publicOnly) {
            if ($this->encryption === 'none' && $this->username !== '') {
                throw new \RuntimeException('Refusing to send SMTP credentials without encryption. Choose TLS or SSL.');
            }
            // Connect to the checked IP (no second DNS lookup) while TLS still verifies the real host name.
            $target = self::publicAddress($this->host, $this->port);
            $target = str_contains($target, ':') ? '[' . $target . ']' : $target;
        }
        $remote = ($this->encryption === 'ssl' ? 'ssl://' : 'tcp://') . $target . ':' . $this->port;
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $this->host, 'SNI_enabled' => true]]);
        $errno = 0;
        $errstr = '';
        $this->socket = @stream_socket_client($remote, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->socket) {
            throw new \RuntimeException("Could not connect to SMTP server {$this->host}:{$this->port} ($errstr)");
        }
        stream_set_timeout($this->socket, $this->timeout);
        $this->expect([220]);
        $ehlo = gethostname() ?: 'localhost';
        $this->cmd('EHLO ' . $ehlo, [250]);
        if ($this->encryption === 'tls') {
            $this->cmd('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new \RuntimeException('STARTTLS negotiation failed.');
            }
            $this->cmd('EHLO ' . $ehlo, [250]);
        }
        if ($this->username !== '') {
            $this->cmd('AUTH LOGIN', [334]);
            $this->cmd(base64_encode($this->username), [334]);
            $this->cmd(base64_encode($this->password), [235], true);
        }
    }

    private function cmd(string $line, array $expect, bool $secret = false): string
    {
        $this->transcript[] = 'C: ' . ($secret ? '***' : $line);
        fwrite($this->socket, $line . "\r\n");
        return $this->expect($expect);
    }

    private function expect(array $codes): string
    {
        $response = '';
        while (($line = fgets($this->socket, 515)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        $this->transcript[] = 'S: ' . trim($response);
        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new \RuntimeException('SMTP error: ' . trim($response ?: 'no response (timeout)'));
        }
        return $response;
    }

    private function close(): void
    {
        if ($this->socket) {
            @fclose($this->socket);
            $this->socket = null;
        }
    }

    private function encodeHeader(string $value): string
    {
        $value = str_replace(["\r", "\n"], '', $value);
        return preg_match('/[^\x20-\x7e]/', $value) ? '=?UTF-8?B?' . base64_encode($value) . '?=' : $value;
    }
}
