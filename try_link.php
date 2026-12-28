<?php
// Resolve a real transfer.it link with the plugin, then download it:
//   php try_link.php 'https://transfer.it/t/...' [output file]
require __DIR__ . '/tests/constants.php';
require __DIR__ . '/TransferIt.php';

if (!isset($argv[1])) {
    fwrite(STDERR, "usage: php try_link.php LINK [OUTPUT]\n");
    exit(2);
}
$plugin = new TransferItHosting($argv[1], 'test', '123456', array());
$result = $plugin->GetDownloadInfo();
if (isset($result[DOWNLOAD_ERROR])) {
    fwrite(STDERR, 'Download Station error ' . $result[DOWNLOAD_ERROR] . "\n");
    exit(1);
}
echo 'name: ', $result[DOWNLOAD_FILENAME], "\n";
if (!isset($argv[2])) {
    exit(0);
}
$curl = curl_init($result[DOWNLOAD_URL]);
$file = fopen($argv[2], 'wb');
curl_setopt($curl, CURLOPT_FILE, $file);
curl_setopt($curl, CURLOPT_FAILONERROR, true);
$done = curl_exec($curl);
fclose($file);
if (!$done) {
    fwrite(STDERR, curl_error($curl) . "\n");
    exit(1);
}
echo 'size: ', filesize($argv[2]), "\n";
