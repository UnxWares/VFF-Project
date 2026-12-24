<?php

declare(strict_types=1);

/*
 * VFF : petit client FastCGI pour verifier.sh. Envoie UNE requête GET au pool PHP-FPM du conteneur
 * (127.0.0.1:9000) et affiche la réponse, pour prouver les restrictions du pool web (disable_functions,
 * open_basedir...) avec la configuration réelle de PHP-FPM, pas celle de la ligne de commande.
 * Usage (dans le conteneur vff-php) : php /usr/local/lib/vff/fcgi-essai.php /tmp/essai.php
 */

$script = $argv[1] ?? '';
if ($script === '' || ! str_starts_with($script, '/tmp/')) {
    fwrite(STDERR, "usage : fcgi-essai.php /tmp/<script>.php\n");
    exit(2);
}

$socket = stream_socket_client('tcp://127.0.0.1:9000', $errno, $errstr, 5);
if ($socket === false) {
    fwrite(STDERR, "connexion à PHP-FPM impossible : {$errstr}\n");
    exit(1);
}

$record = static fn (int $type, string $content, int $id = 1): string => pack('CCnnCx', 1, $type, $id, strlen($content), 0).$content;
$pair = static function (string $name, string $value): string {
    $length = static fn (int $n): string => $n < 128 ? chr($n) : pack('N', $n | 0x80000000);

    return $length(strlen($name)).$length(strlen($value)).$name.$value;
};

$params = '';
foreach ([
    'GATEWAY_INTERFACE' => 'CGI/1.1',
    'REQUEST_METHOD' => 'GET',
    'SCRIPT_FILENAME' => $script,
    'SCRIPT_NAME' => basename($script),
    'REQUEST_URI' => '/'.basename($script),
    'QUERY_STRING' => '',
    'SERVER_PROTOCOL' => 'HTTP/1.1',
    'REMOTE_ADDR' => '127.0.0.1',
] as $name => $value) {
    $params .= $pair($name, $value);
}

fwrite($socket, $record(1, pack('nCxxxxx', 1, 0)).$record(4, $params).$record(4, '').$record(5, ''));

$stdout = '';
while (! feof($socket)) {
    $header = fread($socket, 8);
    if ($header === false || strlen($header) < 8) {
        break;
    }
    $h = unpack('Cversion/Ctype/nid/nlength/Cpadding/Creserved', $header);
    $content = $h['length'] > 0 ? stream_get_contents($socket, $h['length']) : '';
    if ($h['padding'] > 0) {
        fread($socket, $h['padding']);
    }
    if ($h['type'] === 6 || $h['type'] === 7) {
        $stdout .= $content;
    }
    if ($h['type'] === 3) {
        break;
    }
}
fclose($socket);

$parts = explode("\r\n\r\n", $stdout, 2);
echo $parts[1] ?? $stdout, "\n";
