<?php
// Offline tests: php tests/run.php
// The answers in tests/responses have the shape of real ones, with made-up
// identifiers, keys and names.
error_reporting(E_ALL);
set_error_handler(function ($type, $message, $file, $line) {
    throw new ErrorException($message, 0, $type, $file, $line);
});
require __DIR__ . '/constants.php';
require __DIR__ . '/../TransferIt.php';

const LINK = 'https://transfer.it/t/AAECAwQFBgcI';

class OfflineHosting extends TransferItHosting {
    public $answers = array();
    public $calls   = array();

    protected function pause() {}

    protected function post($url, $body) {
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $command = json_decode($body, true);
        $this->calls[] = array('query' => $query, 'command' => $command[0]);
        return array_shift($this->answers);
    }
}

function plugin($link, $answers) {
    $plugin = new OfflineHosting($link, 'test', '123456', array());
    foreach ($answers as $answer) {
        $path = __DIR__ . '/responses/' . $answer . '.json';
        $plugin->answers[] = is_string($answer) && is_file($path) ? file_get_contents($path) : $answer;
    }
    return $plugin;
}

$failures = 0;
function check($name, $expected, $actual) {
    global $failures;
    $ok = $expected === $actual;
    echo $ok ? 'ok    ' : 'FAIL  ', $name, "\n";
    if (!$ok) {
        $failures++;
        echo '      expected ', var_export($expected, true), "\n      got      ", var_export($actual, true), "\n";
    }
}

function success($name) {
    return array(
        'downloadurl'        => 'https://storage.example.org/dl/token',
        'filename'           => $name,
        'isparalleldownload' => false,
    );
}

// One file: its own name, not the title, with path characters replaced
$p = plugin(LINK, array('info_single', 'tree_single', 'download'));
check('single file', success('Été 1_2.txt'), $p->GetDownloadInfo());
check('single file: handle', 'FILEHNDL', $p->calls[2]['command']['n']);
check('decrypted copy requested', 1, $p->calls[2]['command']['pt']);
check('info asked without x', false, isset($p->calls[0]['query']['x']));

// Several files: the archive
$p = plugin(LINK, array('info_multiple', 'download'));
check('several files', success('Two files.zip'), $p->GetDownloadInfo());
check('several files: handle', 'ZIPHANDL', $p->calls[1]['command']['n']);
check('several files: x', 'AAECAwQFBgcI', $p->calls[1]['query']['x']);
check('no password sent', false, isset($p->calls[1]['query']['pw']));

// Password. Expected tokens computed separately with Python's hashlib.
$p = plugin(LINK . '?pw=correct%20horse', array('info_protected', 'download'));
check('password', success('Secret.zip'), $p->GetDownloadInfo());
check('password token', 'nI0e1rCw54qSu7aJ8_IcB3JZ4LbDVIUnVWvTbn-AmG8', $p->calls[1]['query']['pw']);
$p = plugin('https://transfer.it/t/QVFJREJBVUdCd2dKQ2dzTURRNFBFQQ?pw=correct+horse', array('info_protected', 'download'));
$p->GetDownloadInfo();
check('password token, recipient link', 'QysdL4U--EKOmoxwrD47FxPJvKK_c4qoEuO6FapdMdk', $p->calls[1]['query']['pw']);

// Fast link, and the list that hands it to Download Station
$p = plugin(LINK . '.dl', array('info_multiple', 'download'));
check('fast link', success('Two files.zip'), $p->GetDownloadInfo());
check('fast link: x', 'AAECAwQFBgcI', $p->calls[1]['query']['x']);
$p = plugin(LINK, array('info_single', 'tree_single'));
check('list', array(
    'list_name'  => 'Été 1_2.txt',
    'list_files' => array(array('downloadurl' => LINK . '.dl', 'filename' => 'Été 1_2.txt')),
), $p->GetFileList());
$p = plugin(LINK . '?pw=a%26b', array('info_protected'));
$list = $p->GetFileList();
check('list keeps the password', LINK . '.dl?pw=a%26b', $list['list_files'][0]['downloadurl']);
check('list of a dead link', false, plugin(LINK, array('[-9]'))->GetFileList());

// Errors
$cases = array(
    'other site'         => array('https://example.org/t/AAECAwQFBgcI', array(), ERR_BROKEN_LINK),
    'lookalike site'     => array('https://nottransfer.it/t/AAECAwQFBgcI', array(), ERR_BROKEN_LINK),
    'no identifier'      => array('https://transfer.it/start', array(), ERR_BROKEN_LINK),
    'unknown transfer'   => array(LINK, array('[-9]'), ERR_BROKEN_LINK),
    'bare error'         => array(LINK, array('-9'), ERR_BROKEN_LINK),
    'error in an object' => array(LINK, array('[{"e":-9,"u":7}]'), ERR_BROKEN_LINK),
    'expired'            => array(LINK, array('[-8]'), ERR_FILE_NO_EXIST),
    'taken down'         => array(LINK, array('[-16]'), ERR_FILE_NO_EXIST),
    'access limit'       => array(LINK, array('[-19]'), ERR_FILE_NO_EXIST),
    'empty transfer'     => array(LINK, array('[{"size":[0,0,1,0,0]}]'), ERR_FILE_NO_EXIST),
    'password missing'   => array(LINK, array('info_protected'), ERR_REQUIRED_ACCOUNT),
    'password wrong'     => array(LINK . '?pw=x', array('info_protected', '-14'), ERR_REQUIRED_ACCOUNT),
    'archive not ready'  => array(LINK, array('info_preparing'), ERR_TRY_IT_LATER),
    'quota'              => array(LINK, array('info_multiple', '[-17]'), ERR_TRY_IT_LATER),
    'network down'       => array(LINK, array(false), ERR_TRY_IT_LATER),
    'not JSON'           => array(LINK, array('<html>'), ERR_TRY_IT_LATER),
    'always busy'        => array(LINK, array('-3', '-3', '-3'), ERR_TRY_IT_LATER),
    'unknown error'      => array(LINK, array('[-2]'), ERR_UNKNOWN),
    'no address'         => array(LINK, array('info_multiple', '[{"s":4}]'), ERR_UNKNOWN),
);
foreach ($cases as $name => $case) {
    check($name, array('error' => $case[2]), plugin($case[0], $case[1])->GetDownloadInfo());
}

$p = plugin(LINK, array('-3', 'info_multiple', 'download'));
check('busy, then fine', success('Two files.zip'), $p->GetDownloadInfo());

echo $failures === 0 ? "all passed\n" : "$failures failed\n";
exit($failures === 0 ? 0 : 1);
