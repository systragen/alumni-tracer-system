<?php
// email_check.php
// One place that decides whether an email address is acceptable for a real alumni record.
//
//  - must look like an email address
//  - must not be on a reserved test domain (.test, .invalid, .example, .localhost, .local, example.com),
//    because mail to those can never be delivered
//  - the domain must exist (has a mail server). This DNS check is skipped automatically when this
//    computer has no working DNS, so being offline never blocks a valid address.
//
// For demos with fake data only, add this line to config.php, then remove it again for real use:
//     define('ALLOW_TEST_EMAILS', true);

/** Returns null if the address is acceptable, otherwise a short reason. */
function email_check_problem(string $email): ?string
{
    $email = trim($email);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'is not a valid email address';
    }
    if (defined('ALLOW_TEST_EMAILS') && ALLOW_TEST_EMAILS) {
        return null;
    }

    $domain = strtolower(substr(strrchr($email, '@'), 1));
    if (preg_match('/(^|\.)(test|invalid|example|localhost|local)$/', $domain)
        || in_array($domain, ['example.com', 'example.org', 'example.net'], true)) {
        return "uses a test domain ($domain) that cannot receive mail";
    }

    static $dns_works = null, $seen = [];
    if ($dns_works === null) {
        $probe = @gethostbyname('smtp.gmail.com');
        $dns_works = ($probe !== 'smtp.gmail.com');
    }
    if ($dns_works && function_exists('checkdnsrr')) {
        if (!isset($seen[$domain])) {
            $seen[$domain] = @checkdnsrr($domain . '.', 'MX') || @checkdnsrr($domain . '.', 'A');
        }
        if (!$seen[$domain]) {
            return "has a domain ($domain) that does not exist";
        }
    }
    return null;
}
