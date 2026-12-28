<?php
/*
    Transfer.it support for Synology Download Station.

    transfer.it stores files encrypted, but it holds the keys itself: asked with
    pt=1, its API returns a storage address that serves the file already
    decrypted. Download Station can therefore fetch it as is. Without pt=1 the
    same call returns the encrypted bytes, which would be useless here.

    The page's download button uses another address, cs/g?x=...&n=..., which
    sends visitors without a transfer.it Referer back to the page. Download
    Station sends none, and would save that page in place of the file. The API
    call is the page's own second route and has no such condition.

    Before it calls a plugin, Download Station sends a HEAD request to the link,
    three times with a 30-second timeout. transfer.it never answers HEAD on a
    page, so a plain link waits about 90 seconds. It does answer, with a 404,
    when the path ends like a file name, and Download Station then goes on. Hence
    the ".dl" suffix, accepted in links and added by GetFileList.

    The version lives in INFO only. Syntax is kept compatible with PHP 7.
*/

class TransferItHosting {

    const API = 'https://g.api.mega.co.nz/cs';
    const ATTEMPTS = 3;

    // Error codes of the MEGA API
    const EAGAIN = -3;
    const EKEY   = -14;

    private $url;

    // Without a saved account, Download Station passes a dummy login and
    // password, so a transfer password can only come from the link itself.
    public function __construct($Url, $Username, $Password, $HostInfo) {
        $this->url = $Url;
    }

    // -------------------------------------------------------------------------
    // Called by Download Station
    // -------------------------------------------------------------------------

    public function GetDownloadInfo() {
        $target = $this->resolve();
        if (!is_array($target)) {
            return $this->error($target);
        }

        $command = array('a' => 'g', 'n' => $target['handle'], 'pt' => 1, 'g' => 1, 'ssl' => 1);
        $node = $this->request($command, $target['access']);
        if (!is_array($node)) {
            return $this->error($this->translate($node));
        }
        if (empty($node['g']) || !is_string($node['g']) || strpos($node['g'], 'https://') !== 0) {
            return $this->error(ERR_UNKNOWN);
        }

        return array(
            DOWNLOAD_URL                => $node['g'],
            DOWNLOAD_FILENAME           => $target['name'],
            // In parallel, Download Station runs "lftp pget", which gives up on
            // all the pieces but the first as soon as one of them fails: a
            // 310 GB task fell from 45% to 13% when resumed after a pause. One
            // connection was about as fast.
            DOWNLOAD_ISPARALLELDOWNLOAD => false,
        );
    }

    // Called when the user asks to see the content before downloading. The task
    // is then created with the address given here, which is the fast one. On
    // failure, false makes Download Station create an ordinary task, and
    // GetDownloadInfo reports the error.
    public function GetFileList() {
        $target = $this->resolve();
        if (!is_array($target)) {
            return false;
        }
        $link = $this->parseLink($this->url);
        $url  = 'https://transfer.it/t/' . $link['id'] . '.dl';
        if ($link['password'] !== '') {
            $url .= '?pw=' . rawurlencode($link['password']);
        }
        return array(
            DOWNLOAD_LIST_NAME  => $target['name'],
            DOWNLOAD_LIST_FILES => array(array(DOWNLOAD_URL => $url, DOWNLOAD_FILENAME => $target['name'])),
        );
    }

    public function Verify($ClearCookie) {
        return USER_IS_FREE;
    }

    // -------------------------------------------------------------------------
    // Link and names
    // -------------------------------------------------------------------------

    // What to download: handle, name and access parameters, or a Download
    // Station error code
    private function resolve() {
        $link = $this->parseLink($this->url);
        if ($link === null) {
            return ERR_BROKEN_LINK;
        }

        // Sent without x=, this request answers even for a protected transfer
        $info = $this->request(array('a' => 'xi', 'xh' => $link['id']), array());
        if (!is_array($info)) {
            return $this->translate($info);
        }

        $access = array('x' => $link['id']);
        if (!empty($info['pw'])) {
            if ($link['password'] === '') {
                return ERR_REQUIRED_ACCOUNT;
            }
            $access['pw'] = $this->passwordToken($link['id'], $link['password']);
        }

        $files = isset($info['size'][1]) ? (int) $info['size'][1] : 0;
        if ($files < 1) {
            return ERR_FILE_NO_EXIST;
        }
        if ($files === 1) {
            $target = $this->singleFile($access);
            if (!is_array($target)) {
                return $this->translate($target);
            }
        } elseif (empty($info['z'])) {
            // The server is still preparing the archive
            return ERR_TRY_IT_LATER;
        } else {
            $title  = isset($info['t']) ? $this->decode($info['t']) : '';
            $target = array('handle' => $info['z'], 'name' => ($title !== '' ? $title : $link['id']) . '.zip');
        }

        $target['name']   = $this->safeName($target['name']);
        $target['access'] = $access;
        return $target;
    }

    private function parseLink($url) {
        if (!preg_match('#^https?://(?:www\.)?transfer\.it/t/([A-Za-z0-9_-]{12,})(?:[./?\#]|$)#', $url, $m)) {
            return null;
        }
        $query = array();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $password = isset($query['pw']) && is_string($query['pw']) ? trim($query['pw']) : '';
        return array('id' => $m[1], 'password' => $password);
    }

    // The page derives this token in the browser; the server never sees the
    // password. Links sent to a recipient by email carry a longer identifier,
    // encoded twice, with the salt one byte before the end.
    private function passwordToken($id, $password) {
        $salt = strlen($id) > 12
            ? substr($this->decode($this->decode($id)), -7, 6)
            : substr($this->decode($id), -6);
        $key = hash_pbkdf2('sha256', $password, str_repeat($salt, 3), 100000, 32, true);
        return rtrim(strtr(base64_encode($key), '+/', '-_'), '=');
    }

    private function decode($text) {
        return (string) base64_decode(strtr($text, '-_', '+/'));
    }

    // Handle and name of the only file, or the API error code
    private function singleFile($access) {
        $tree = $this->request(array('a' => 'f', 'c' => 1, 'r' => 1), $access);
        if (!is_array($tree)) {
            return $tree;
        }
        foreach (isset($tree['f']) ? $tree['f'] : array() as $node) {
            if (isset($node['t'], $node['h']) && $node['t'] === 0) {
                $name = isset($node['a'], $node['k']) ? $this->nodeName($node['a'], $node['k']) : '';
                return array('handle' => $node['h'], 'name' => $name !== '' ? $name : $access['x']);
            }
        }
        return null;
    }

    // The name is encrypted with the file key, which the same answer contains:
    // AES-128-CBC over 'MEGA{"n":"..."}', the key being both halves of k XORed.
    private function nodeName($attributes, $key) {
        $key = $this->decode($key);
        if (strlen($key) !== 32) {
            return '';
        }
        $plain = openssl_decrypt(
            $this->decode($attributes),
            'AES-128-CBC',
            substr($key, 0, 16) ^ substr($key, 16),
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
            str_repeat("\0", 16)
        );
        if (!is_string($plain) || strpos($plain, 'MEGA{') !== 0) {
            return '';
        }
        $data = json_decode(rtrim(substr($plain, 4), "\0"), true);
        return isset($data['n']) && is_string($data['n']) ? $data['n'] : '';
    }

    // Names come from the sender: nothing in them may act as a path
    private function safeName($name) {
        $name = preg_replace('#[\x00-\x1f\x7f"*/:<>?\\\\|]#', '_', $name);
        return $name === '.' || $name === '..' ? '_' : $name;
    }

    // -------------------------------------------------------------------------
    // API
    // -------------------------------------------------------------------------

    private function error($code) {
        return array(DOWNLOAD_ERROR => $code);
    }

    // $code is an API error, or null when there was no usable answer
    private function translate($code) {
        switch ($code) {
            case -9:            // unknown or removed transfer
                return ERR_BROKEN_LINK;
            case -8:            // expired
            case -16:           // taken down
            case -19:           // access limit reached
                return ERR_FILE_NO_EXIST;
            case self::EKEY:    // wrong password
                return ERR_REQUIRED_ACCOUNT;
            case null:
            case self::EAGAIN:
            case -4:            // rate limit
            case -6:            // too many requests
            case -17:           // quota exceeded
            case -18:           // temporarily unavailable
                return ERR_TRY_IT_LATER;
            default:
                return ERR_UNKNOWN;
        }
    }

    // Returns the answer as an array, an API error code, or null
    private function request($command, $query) {
        $result = null;
        for ($i = 0; $i < self::ATTEMPTS; $i++) {
            if ($i > 0) {
                $this->pause();
            }
            $query['id'] = mt_rand(1, 999999999);
            $result = $this->post(self::API . '?' . http_build_query($query), json_encode(array($command)));
            $result = is_string($result) ? json_decode($result, true) : null;
            // An error is either a bare number, [number] or [{"e": number}]
            if (is_array($result)) {
                $result = isset($result[0]) ? $result[0] : null;
            }
            if (is_array($result) && isset($result['e']) && is_int($result['e'])) {
                $result = $result['e'];
            }
            if ($result !== self::EAGAIN) {
                break;
            }
        }
        return is_array($result) || is_int($result) ? $result : null;
    }

    // Overridden by the tests
    protected function pause() {
        sleep(1);
    }

    // Overridden by the tests
    protected function post($url, $body) {
        $curl = curl_init($url);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        curl_setopt($curl, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($curl, CURLOPT_TIMEOUT, 20);
        return curl_exec($curl);
    }
}
