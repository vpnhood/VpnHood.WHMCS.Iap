<?php
/**
 * web-code.test.php — the client area's "Add a code" for a customer who has only used the website
 * (index.php?m=vpnhoodiap&action=codes):
 *
 *   1. the home page links the codes page, from the Services menu and the products panel's foot;
 *   2. a string that is not an access code is refused, and nothing is made;
 *   3. a code as people type it (dashes and all) is saved: the client gets the app-side account row
 *      the password grant would make, bound to it, holding the code without its separators. Before
 *      this the page said "saved" and dropped the code, as the slot lives on that row;
 *   4. the page shows the code in the app's groups of four;
 *   5. the app's password sign-in finds that same row, so the code reaches the app;
 *   6. Remove empties the slot.
 *
 * A throwaway client and login on @vpnhood.test, removed again with the module rows made for it.
 */

require __DIR__ . '/lib/common.php';

requireIapLib(
    'ApiException.php',
    'IapRepository.php',
    'Auth/PasswordSignInService.php',
);

use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\VpnHoodIap\Auth\PasswordSignInService;
use WHMCS\Module\Addon\VpnHoodIap\IapRepository;
use WHMCS\User\User;

/** The website as one browser sees it: one cookie jar, redirects reported rather than followed. */
final class CodesBrowser
{
    private string $jar;

    public function __construct()
    {
        $this->jar = (string) tempnam(sys_get_temp_dir(), 'iap-webcode-');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    /** @return array{0: int, 1: string, 2: string} status, Location, body */
    public function go(string $method, string $path, array $form = []): array
    {
        $curl = curl_init(SITE_URL . '/' . ltrim($path, '/'));
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_TIMEOUT        => 30,
        ]);
        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $raw = (string) curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        curl_close($curl);
        $location = preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $headerSize), $m) ? $m[1] : '';

        return [$status, $location, substr($raw, $headerSize)];
    }

    public function signIn(string $email, string $password): bool
    {
        [, , $page] = $this->go('GET', 'index.php?rp=/login');
        $token = preg_match('~name="token" value="([^"]+)"~', $page, $m) ? $m[1] : '';
        [$status, $location] = $this->go('POST', 'index.php?rp=/login', ['token' => $token, 'username' => $email, 'password' => $password]);

        return $status === 302 && !str_contains($location, 'login');
    }

    /** POST one of the codes page's forms, with the page's own token for it. */
    public function codesForm(string $do, array $fields): string
    {
        [, , $page] = $this->go('GET', 'index.php?m=vpnhoodiap&action=codes');
        $token = preg_match('~name="do" value="' . preg_quote($do, '~') . '">\s*<input type="hidden" name="token" value="([^"]+)"~', $page, $m) ? $m[1] : '';
        if ($token === '') {
            throw new RuntimeException("the codes page has no '$do' form");
        }
        [, , $body] = $this->go('POST', 'index.php?m=vpnhoodiap&action=codes', ['do' => $do, 'token' => $token] + $fields);

        return $body;
    }
}

$marker = 'webcode-' . bin2hex(random_bytes(4));
$email = "$marker@vpnhood.test";
$password = 'Web-' . bin2hex(random_bytes(8)) . '!a9';
$clientId = 0;
$typed = '1212-5638-4026-8051-5648';      // a shared valid vector (tests/unit/access-code-vectors.json)
$stored = '12125638402680515648';
$rowsOf = fn (int $client) => Capsule::table('mod_vpnhood_iap_users')->where('client_id', $client)->get()->all();

try {
    $added = localAPI('AddClient', [
        'firstname' => 'Web', 'lastname' => 'Code', 'email' => $email, 'password2' => $password,
        'country' => 'US', 'skipvalidation' => true, 'noemail' => true,
    ]);
    if (($added['result'] ?? '') !== 'success') {
        throw new RuntimeException('AddClient failed: ' . json_encode($added));
    }
    $clientId = (int) $added['clientid'];
    $login = User::whereRaw('LOWER(email) = ?', [$email])->first();
    $login?->setEmailVerificationCompleted(); // past VpnHood! Verify's gate, where installed

    $browser = new CodesBrowser();
    $browser->signIn($email, $password) ? ok('the website-only client signs in') : bad('sign-in failed');

    // 1. the ways to the page
    [, , $home] = $browser->go('GET', 'clientarea.php');
    str_contains($home, 'Your premium codes') ? ok('the Services menu names Your premium codes')
        : bad('no "Your premium codes" on the home page');
    str_contains($home, 'Have a premium code? Add it to your account') ? ok('the products panel links the codes page')
        : bad('the products panel has no line for the codes page');

    $rowsOf($clientId) === [] ? ok('no app-side row before adding a code') : bad('an app-side row existed already');

    // 2. not a code
    $body = $browser->codesForm('import', ['accessCode' => '1234-5678']);
    str_contains($body, 'look like a premium code') ? ok('a string that is not a code is refused')
        : bad('no refusal for a malformed code');
    $rowsOf($clientId) === [] ? ok('a refused code makes nothing') : bad('a refused code made a row');

    // 3. a code as typed
    $body = $browser->codesForm('import', ['accessCode' => $typed]);
    str_contains($body, 'Your code was added') ? ok('the page says the code was added') : bad('no saved notice');
    $rows = $rowsOf($clientId);
    count($rows) === 1 ? ok('one app-side row, bound to the client') : bad('expected 1 row, found ' . count($rows));
    ($rows[0]->uploaded_access_code ?? null) === $stored ? ok('the slot holds the code without its separators')
        : bad('slot holds ' . var_export($rows[0]->uploaded_access_code ?? null, true));

    // 4. as the app shows it
    [, , $page] = $browser->go('GET', 'index.php?m=vpnhoodiap&action=codes');
    str_contains($page, '>' . $typed . '</code>') ? ok('the page shows the code in groups of four')
        : bad('the code is not shown grouped');

    // 5. the app's password sign-in lands on the same row
    $appRow = (new PasswordSignInService(new IapRepository()))->signInToModuleAccount(User::find((int) $login->id));
    (int) $appRow['id'] === (int) $rows[0]->id ? ok('the app\'s password sign-in finds the same row')
        : bad('the app signed in to row ' . $appRow['id'] . ', not ' . $rows[0]->id);
    $repoCode = Capsule::table('mod_vpnhood_iap_users')->where('id', (int) $appRow['id'])->value('uploaded_access_code');
    $repoCode === $stored ? ok('and finds the code there') : bad('the app\'s row holds ' . var_export($repoCode, true));

    // 6. Remove
    $browser->codesForm('remove-import', ['confirm' => 'yes']);
    Capsule::table('mod_vpnhood_iap_users')->where('id', (int) $rows[0]->id)->value('uploaded_access_code') === null
        ? ok('Remove empties the slot') : bad('the slot still holds a code after Remove');
} catch (\Throwable $e) {
    bad('unexpected: ' . $e->getMessage());
} finally {
    $userIds = Capsule::table('mod_vpnhood_iap_users')->where('client_id', $clientId ?: -1)->pluck('id')->all();
    if ($userIds !== []) {
        Capsule::table('mod_vpnhood_iap_sessions')->whereIn('user_id', $userIds)->delete();
        Capsule::table('mod_vpnhood_iap_identities')->whereIn('user_id', $userIds)->delete();
        Capsule::table('mod_vpnhood_iap_users')->whereIn('id', $userIds)->delete();
    }
    if ($clientId > 0) {
        $deleted = localAPI('DeleteClient', ['clientid' => $clientId, 'deleteusers' => true]);
        ($deleted['result'] ?? '') === 'success' ? ok('fixtures cleaned up') : bad('cleanup: ' . json_encode($deleted));
    }
}

finish();
