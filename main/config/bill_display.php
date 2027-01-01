<?php
/**
 * What goes on the printed customer bill, beyond the numbers.
 *
 * The amounts, tax and business ID are decided elsewhere (config/bill_rules.php, Settings › Tax
 * and bill). This file is only about what the restaurant wants its bill to *say*: whether the
 * email and the online-menu link are printed, whether the logo goes on top, and the line at the
 * foot of the slip.
 *
 * Why it is a setting. A takeaway counter wants the slip as short as possible, because the roll
 * costs money and nobody reads it. A hotel restaurant putting a bill in front of a guest wants
 * the email on it so the guest can write in about the meal. Neither is wrong, so neither can be
 * the hard-coded answer - and the same bill must come out of the POS and the Orders page, which
 * until now disagreed: the Orders page printed the email, the POS never did.
 *
 * Columns on users, added on first use like the rest of this codebase:
 *   bill_show_email    0/1  print "Email: ..." under the phone number
 *   bill_show_website  0/1  print "Website Menu: ..." - the restaurant's own page
 *   bill_show_logo     0/1  print the logo above the name (default on, as it has always been)
 *   bill_show_name     0/1  print the restaurant name above the address (default on)
 *   bill_footer_note   text replaces "Thank You! Visit Again!" at the foot; blank keeps it
 */

if (!function_exists('billDisplayEnsure')) {
    /** Adds the columns once per request. Never inside a transaction (DDL would commit it). */
    function billDisplayEnsure(PDO $conn): void
    {
        static $done = false;
        if ($done || $conn->inTransaction()) return;
        $done = true;
        $cols = [
            'bill_show_email'   => "ALTER TABLE users ADD COLUMN bill_show_email TINYINT(1) NOT NULL DEFAULT 0",
            'bill_show_website' => "ALTER TABLE users ADD COLUMN bill_show_website TINYINT(1) NOT NULL DEFAULT 0",
            'bill_show_logo'    => "ALTER TABLE users ADD COLUMN bill_show_logo TINYINT(1) NOT NULL DEFAULT 1",
            'bill_show_name'    => "ALTER TABLE users ADD COLUMN bill_show_name TINYINT(1) NOT NULL DEFAULT 1",
            'bill_footer_note'  => "ALTER TABLE users ADD COLUMN bill_footer_note VARCHAR(120) NOT NULL DEFAULT ''",
        ];
        foreach ($cols as $col => $sql) {
            try {
                $conn->query("SELECT `$col` FROM users LIMIT 1");
            } catch (PDOException $e) {
                try { $conn->exec($sql); } catch (PDOException $e2) { error_log("bill_display $col: " . $e2->getMessage()); }
            }
        }
    }
}

if (!function_exists('billDisplay')) {
    /**
     * What this restaurant's bill shows. Always returns every key, so a caller never has to
     * guess: a database that has not caught up yet simply gets the defaults.
     *
     * @return array{show_email:bool,show_website:bool,show_logo:bool,show_name:bool,footer_note:string,email:string,website:string,address:string}
     */
    function billDisplay(PDO $conn, string $rid): array
    {
        // address rides along so Settings can say what the bill would open with instead of the
        // name; the print path reads the address it is already rendering, not this copy.
        $out = ['show_email' => false, 'show_website' => false, 'show_logo' => true,
                'show_name' => true, 'footer_note' => '', 'email' => '', 'website' => '',
                'address' => ''];
        billDisplayEnsure($conn);
        try {
            $st = $conn->prepare('SELECT email, restaurant_name, address, custom_domain, embed_enabled,
                    bill_show_email, bill_show_website, bill_show_logo, bill_show_name,
                    bill_footer_note
                FROM users WHERE restaurant_id = ? LIMIT 1');
            $st->execute([$rid]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) return $out;

            $out['show_email']   = (int)($row['bill_show_email'] ?? 0) === 1;
            $out['show_website'] = (int)($row['bill_show_website'] ?? 0) === 1;
            $out['show_logo']    = (int)($row['bill_show_logo'] ?? 1) === 1;
            // Only honoured when the address can carry the name instead - see rgBillNameHtml.
            $out['show_name']    = (int)($row['bill_show_name'] ?? 1) === 1;
            $out['footer_note']  = trim((string)($row['bill_footer_note'] ?? ''));
            $out['email']        = trim((string)($row['email'] ?? ''));
            $out['website']      = billDisplaySiteUrl($conn, $row);
            $out['address']      = trim((string)($row['address'] ?? ''));
        } catch (Throwable $e) {
            error_log('billDisplay: ' . $e->getMessage());
        }
        return $out;
    }
}

if (!function_exists('billDisplaySiteUrl')) {
    /**
     * The address a customer can type in. Their own domain once it is live (users.embed_enabled,
     * see main/website/custom-domain.php), otherwise their page on the main site. Printed without
     * the scheme - nobody types "https://" off a receipt, and the roll is 32 characters wide.
     */
    function billDisplaySiteUrl(PDO $conn, array $row): string
    {
        $domain = trim((string)($row['custom_domain'] ?? ''));
        if ($domain !== '' && (int)($row['embed_enabled'] ?? 0) === 1) {
            return preg_replace('#^https?://#i', '', rtrim($domain, '/'));
        }
        $name = trim((string)($row['restaurant_name'] ?? ''));
        if ($name === '') return '';
        require_once __DIR__ . '/slug_history.php';
        $slug = rgRestaurantSlug($name);
        return $slug === '' ? '' : 'restrogrow.com/' . $slug;
    }
}
