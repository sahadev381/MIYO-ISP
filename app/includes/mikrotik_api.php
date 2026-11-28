<?php
/**
 * MikroTik RouterOS API Client (simplified)
 * For full RouterOS API, use api/routeros_api.class.php instead.
 * This class provides basic connect/comm/disconnect functionality.
 */
class RouterosAPI {
    private $socket;
    public $port = 8728;
    public $timeout = 3;
    private $connected = false;

    public function connect($ip, $user, $pass) {
        $this->socket = @fsockopen($ip, $this->port, $errno, $errstr, $this->timeout);
        if (!$this->socket) return false;

        stream_set_timeout($this->socket, $this->timeout);

        // Send login command
        fwrite($this->socket, "/login\n=name=$user\n=password=$pass\n");
        $response = fread($this->socket, 1024);

        if (strpos($response, '!done') !== false) {
            $this->connected = true;
            return true;
        }
        return false;
    }

    /**
     * Send a RouterOS command and return the response.
     * @param string $command  e.g. '/ip/firewall/address-list/print'
     * @param array $args  Query arguments
     * @return array  Parsed response rows
     */
    public function comm($command, $args = []) {
        if (!$this->connected) return [];

        // Build the command string
        $cmd = $command;
        foreach ($args as $key => $value) {
            if (is_array($value)) continue;
            $cmd .= "\n=$key=$value";
        }
        $cmd .= "\n";

        fwrite($this->socket, $cmd);

        // Read response
        $response = '';
        while (!feof($this->socket)) {
            $line = fgets($this->socket, 4096);
            $response .= $line;
            if (strpos($line, '!done') !== false || strpos($line, '!trap') !== false) {
                break;
            }
        }

        // Parse response into rows
        $rows = [];
        $current = [];
        $lines = explode("\n", $response);

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '!re') {
                if (!empty($current)) $rows[] = $current;
                $current = [];
            } elseif ($line === '!done' || $line === '!trap' || $line === '') {
                if (!empty($current)) $rows[] = $current;
                $current = [];
            } elseif (strpos($line, '=') === 0) {
                $parts = explode('=', $line, 3);
                if (count($parts) >= 3) {
                    $current[$parts[1]] = $parts[2];
                }
            } elseif (strpos($line, '.id=') !== false) {
                $parts = explode('=', $line, 2);
                if (count($parts) === 2) {
                    $current['.id'] = $parts[1];
                }
            }
        }

        if (!empty($current)) $rows[] = $current;

        return $rows;
    }

    public function disconnect() {
        if ($this->socket) {
            fclose($this->socket);
            $this->socket = null;
        }
        $this->connected = false;
    }
}
