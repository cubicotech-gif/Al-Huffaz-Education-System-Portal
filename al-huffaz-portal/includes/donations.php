<?php
/**
 * Direct donations (no account, no student sponsorship).
 *
 *   /donate-now/            public donation page (also shortcode [alhuffaz_donate])
 *   card                    -> Bank Alfalah APG via /alfalah-pay/?donation=ID&t=TOKEN
 *   bank transfer           -> donor uploads receipt, admin verifies
 *
 * Records live in their own `donation` post type and never touch students or
 * sponsorships. Gateway meta keys (amount, gateway_order_ref, gateway_status,
 * verification_status, transaction_id) match the sponsorship ones so the
 * existing Alfalah return/listener code can confirm them unchanged.
 */

defined('ABSPATH') || exit;

define('AHDON_SLUG', 'donate-now');
define('AHDON_MIN', 100);        // PKR
define('AHDON_MAX', 5000000);    // PKR

/* ============================================================================
 * 1. POST TYPE (admin only)
 * ========================================================================== */

add_action('init', function () {
    $cap = 'manage_options';
    register_post_type('donation', array(
        'labels' => array('name' => 'Donations', 'singular_name' => 'Donation', 'menu_name' => 'Donations',
                          'all_items' => 'All Donations', 'edit_item' => 'Donation', 'search_items' => 'Search Donations'),
        'public'          => false,
        'show_ui'         => true,
        'show_in_menu'    => true,
        'menu_icon'       => 'dashicons-heart',
        'menu_position'   => 59,
        'supports'        => array('title'),
        'map_meta_cap'    => true,
        'capabilities'    => array(
            'edit_post' => $cap, 'read_post' => $cap, 'delete_post' => $cap,
            'edit_posts' => $cap, 'edit_others_posts' => $cap, 'delete_posts' => $cap,
            'delete_others_posts' => $cap, 'publish_posts' => $cap, 'read_private_posts' => $cap,
            'create_posts' => 'do_not_allow',
        ),
    ));
}, 5);

function ahdon_purposes() {
    return apply_filters('ahdon_purposes', array(
        'general'   => 'General Fund (where needed most)',
        'zakat'     => 'Zakat',
        'sadaqah'   => 'Sadaqah',
        'education' => 'Education & Students',
        'building'  => 'Building / Facilities',
    ));
}

function ahdon_bank_details() {
    return trim((string) get_option('ahdon_bank_details', ''));
}

// Donations are manual (bank/wallet transfer + receipt). Card is OFF unless
// AHDON_ALLOW_CARD is explicitly defined true in wp-config.php.
function ahdon_card_enabled() {
    if (!defined('AHDON_ALLOW_CARD') || !AHDON_ALLOW_CARD) return false;
    if (!function_exists('ahalfa_settings')) return false;
    $s = ahalfa_settings();
    return $s['enabled'] === 'yes';
}

/* ============================================================================
 * 2. ROUTE  /donate-now/   + shortcode
 * ========================================================================== */

add_action('init', 'ahdon_dispatch', 98);
function ahdon_dispatch() {
    $path = trim((string) parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH), '/');
    if (!preg_match('#(^|/)' . preg_quote(AHDON_SLUG, '#') . '/?$#', $path)) return;

    nocache_headers();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ahdon_submit'])) {
        ahdon_handle_submit();   // redirects, or renders errors
        exit;
    }
    if (!empty($_GET['ref']) && !empty($_GET['result'])) {
        ahdon_page(ahdon_result_html(sanitize_text_field($_GET['result']), sanitize_text_field($_GET['ref'])));
        exit;
    }
    ahdon_page(ahdon_form_html());
    exit;
}

add_shortcode('alhuffaz_donate', function () { return ahdon_form_html(); });

/* ============================================================================
 * 3. SUBMIT
 * ========================================================================== */

function ahdon_ip() {
    return isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field($_SERVER['REMOTE_ADDR']) : '';
}

function ahdon_handle_submit() {
    $errors = array();
    $old = wp_unslash($_POST);

    if (!isset($_POST['ahdon_nonce']) || !wp_verify_nonce($_POST['ahdon_nonce'], 'ahdon_submit')) {
        $errors[] = 'Your session expired. Please try again.';
    }
    if (!empty($_POST['ahdon_website'])) { // honeypot
        wp_die('Thank you.', '', array('response' => 200));
    }
    $rl_key = 'ahdon_rl_' . md5(ahdon_ip());
    $count  = (int) get_transient($rl_key);
    if ($count >= 8) { $errors[] = 'Too many attempts. Please try again later.'; }

    $name    = sanitize_text_field($old['donor_name'] ?? '');
    $email   = sanitize_email($old['donor_email'] ?? '');
    $phone   = sanitize_text_field($old['donor_phone'] ?? '');
    $country = sanitize_text_field($old['donor_country'] ?? '');
    $message = sanitize_textarea_field($old['donor_message'] ?? '');
    $amount  = (int) round((float) ($old['amount'] ?? 0));
    $purpose = sanitize_key($old['purpose'] ?? 'general');
    $method  = ($old['method'] ?? '') === 'bank' ? 'bank' : 'card';
    $txn_in  = sanitize_text_field($old['bank_txn'] ?? '');

    if ($name === '')            $errors[] = 'Please enter your name.';
    if (!is_email($email))       $errors[] = 'Please enter a valid email address (your receipt is sent here).';
    if ($amount < AHDON_MIN)     $errors[] = 'Minimum donation is PKR ' . number_format(AHDON_MIN) . '.';
    if ($amount > AHDON_MAX)     $errors[] = 'For donations above PKR ' . number_format(AHDON_MAX) . ' please contact the school.';
    if (!isset(ahdon_purposes()[$purpose])) $purpose = 'general';
    if ($method === 'card' && !ahdon_card_enabled())   $errors[] = 'Card payment is currently unavailable.';
    if ($method === 'bank' && ahdon_bank_details() === '') $errors[] = 'Bank transfer is currently unavailable.';

    $receipt_url = ''; $receipt_path = '';
    if (!$errors && $method === 'bank') {
        if (empty($_FILES['receipt']['name'])) {
            $errors[] = 'Please upload your payment receipt (photo or PDF).';
        } else {
            $up = ahdon_save_receipt($_FILES['receipt']);
            if (is_wp_error($up)) { $errors[] = $up->get_error_message(); }
            else { $receipt_url = $up['url']; $receipt_path = $up['file']; }
        }
    }

    if ($errors) { ahdon_page(ahdon_form_html($errors, $old)); return; }

    set_transient($rl_key, $count + 1, HOUR_IN_SECONDS);

    $token = wp_generate_password(24, false, false);
    $id = wp_insert_post(array(
        'post_type'   => 'donation',
        'post_status' => 'pending',
        'post_title'  => $name . ' — PKR ' . number_format($amount) . ' (' . ($method === 'card' ? 'Card' : 'Bank transfer') . ')',
    ));
    if (!$id || is_wp_error($id)) { ahdon_page(ahdon_form_html(array('Could not save your donation. Please try again.'), $old)); return; }

    $meta = array(
        'donor_name' => $name, 'donor_email' => $email, 'donor_phone' => $phone, 'donor_country' => $country,
        'donor_message' => $message, 'amount' => $amount, 'currency' => 'PKR', 'purpose' => $purpose,
        'payment_method' => ($method === 'card' ? 'alfalah_card' : 'bank_transfer'),
        'access_token' => $token, 'submission_date' => current_time('mysql'), 'donor_ip' => ahdon_ip(),
        'verification_status' => ($method === 'card' ? 'pending_gateway' : 'pending'),
    );
    foreach ($meta as $k => $v) update_post_meta($id, $k, $v);

    if ($method === 'card') {
        update_post_meta($id, 'gateway', 'alfalah');
        wp_safe_redirect(home_url('/alfalah-pay/?donation=' . $id . '&t=' . $token));
        exit;
    }

    // Bank transfer: receipt uploaded, awaiting admin verification.
    update_post_meta($id, 'transaction_id', $txn_in);
    update_post_meta($id, 'receipt_url', $receipt_url);
    update_post_meta($id, 'receipt_path', $receipt_path);
    ahdon_mail_donor_pending($id);
    ahdon_mail_admin($id, 'New bank-transfer donation awaiting verification');
    wp_safe_redirect(add_query_arg(array('result' => 'pending', 'ref' => $token), home_url('/' . AHDON_SLUG . '/')));
    exit;
}

function ahdon_save_receipt($file) {
    if (!empty($file['error']) || empty($file['size'])) return new WP_Error('r', 'Receipt upload failed. Please try again.');
    if ($file['size'] > 5 * MB_IN_BYTES) return new WP_Error('r', 'Receipt file is too large (max 5 MB).');
    require_once ABSPATH . 'wp-admin/includes/file.php';
    $rand = wp_generate_password(14, false, false);
    $res = wp_handle_upload($file, array(
        'test_form' => false,
        'mimes' => array('jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf'),
        'unique_filename_callback' => function ($dir, $name, $ext) use ($rand) { return 'donation-receipt-' . $rand . $ext; },
    ));
    if (isset($res['error'])) return new WP_Error('r', 'Receipt must be a JPG, PNG or PDF file.');
    return array('url' => $res['url'], 'file' => $res['file']);
}

/* ============================================================================
 * 4. GATEWAY HOOKS (called from alfalah-gateway.php)
 * ========================================================================== */

// Load + validate a donation by id + token (used by /alfalah-pay/?donation=).
function ahdon_load_for_payment($id, $token) {
    $id = (int) $id;
    if (!$id || get_post_type($id) !== 'donation') return 0;
    $real = (string) get_post_meta($id, 'access_token', true);
    if ($real === '' || !hash_equals($real, (string) $token)) return 0;
    return $id;
}

// Called by ahalfa_activate() when the paid record is a donation.
function ahdon_activate($id, $gateway_txn = '') {
    if (get_post_meta($id, 'verification_status', true) === 'approved') return;
    wp_update_post(array('ID' => $id, 'post_status' => 'publish'));
    update_post_meta($id, 'verification_status', 'approved');
    update_post_meta($id, 'gateway_status', 'paid');
    update_post_meta($id, 'paid_at', current_time('mysql'));
    if ($gateway_txn !== '') update_post_meta($id, 'transaction_id', $gateway_txn);
    ahdon_mail_donor_receipt($id);
    ahdon_mail_admin($id, 'Donation received');
}

function ahdon_redirect_result($result, $id) {
    wp_safe_redirect(add_query_arg(array(
        'result' => $result, 'ref' => get_post_meta($id, 'access_token', true),
    ), home_url('/' . AHDON_SLUG . '/')));
    exit;
}

/* ============================================================================
 * 5. EMAILS
 * ========================================================================== */

function ahdon_receipt_no($id) { return 'DON-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT); }

function ahdon_mail_donor_receipt($id) {
    $to = get_post_meta($id, 'donor_email', true);
    if (!is_email($to)) return;
    $site = get_bloginfo('name');
    $body = "Assalamu Alaikum " . get_post_meta($id, 'donor_name', true) . ",\n\n"
          . "JazakAllahu Khairan! We have received your donation.\n\n"
          . "Receipt No: " . ahdon_receipt_no($id) . "\n"
          . "Amount: PKR " . number_format((int) get_post_meta($id, 'amount', true)) . "\n"
          . "Purpose: " . (ahdon_purposes()[get_post_meta($id, 'purpose', true)] ?? 'General') . "\n"
          . "Date: " . get_post_meta($id, 'paid_at', true) . "\n"
          . "Transaction ID: " . get_post_meta($id, 'transaction_id', true) . "\n\n"
          . "You can view/print your receipt any time:\n" . ahdon_receipt_link($id) . "\n\n"
          . "May Allah accept it from you.\n" . $site;
    wp_mail($to, 'Donation receipt ' . ahdon_receipt_no($id) . ' — ' . $site, $body);
}

function ahdon_mail_donor_pending($id) {
    $to = get_post_meta($id, 'donor_email', true);
    if (!is_email($to)) return;
    $body = "Assalamu Alaikum " . get_post_meta($id, 'donor_name', true) . ",\n\n"
          . "Thank you! We received your bank-transfer receipt for PKR "
          . number_format((int) get_post_meta($id, 'amount', true)) . ".\n"
          . "Our team will verify it shortly and email you a confirmation.\n\n"
          . "Reference: " . ahdon_receipt_no($id) . "\n" . get_bloginfo('name');
    wp_mail($to, 'We received your donation receipt — ' . get_bloginfo('name'), $body);
}

function ahdon_mail_admin($id, $subject) {
    $body = $subject . "\n\n"
          . "Ref: " . ahdon_receipt_no($id) . "\n"
          . "Donor: " . get_post_meta($id, 'donor_name', true) . " <" . get_post_meta($id, 'donor_email', true) . ">\n"
          . "Phone: " . get_post_meta($id, 'donor_phone', true) . "\n"
          . "Amount: PKR " . number_format((int) get_post_meta($id, 'amount', true)) . "\n"
          . "Purpose: " . get_post_meta($id, 'purpose', true) . "\n"
          . "Method: " . get_post_meta($id, 'payment_method', true) . "\n"
          . "Review: " . admin_url('post.php?post=' . $id . '&action=edit');
    wp_mail(get_option('admin_email'), '[Donation] ' . $subject, $body);
}

function ahdon_receipt_link($id) {
    return add_query_arg(array('result' => 'success', 'ref' => get_post_meta($id, 'access_token', true)),
                         home_url('/' . AHDON_SLUG . '/'));
}

/* ============================================================================
 * 6. PUBLIC PAGES
 * ========================================================================== */

function ahdon_page($inner) {
    status_header(200);
    ?><!doctype html><html lang="en"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Donate — <?php echo esc_html(get_bloginfo('name')); ?></title>
    <?php echo ahdon_css(); ?></head><body><div class="wrap"><?php echo $inner; ?></div></body></html><?php
}

function ahdon_css() {
    return '<style>
    *{box-sizing:border-box}body{margin:0;background:#f3f6f4;font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#1f2937}
    .wrap{max-width:560px;margin:0 auto;padding:24px 16px 48px}
    .ahdon{background:#fff;border-radius:16px;box-shadow:0 8px 30px rgba(0,0,0,.07);padding:28px}
    .ahdon h1{margin:0 0 6px;font-size:26px;color:#14532d}.ahdon .sub{margin:0 0 22px;color:#6b7280}
    .ahdon label{display:block;font-weight:600;font-size:14px;margin:16px 0 6px}
    .ahdon input[type=text],.ahdon input[type=email],.ahdon input[type=number],.ahdon select,.ahdon textarea{width:100%;padding:12px;border:1px solid #d1d5db;border-radius:10px;font-size:16px;font-family:inherit}
    .ahdon textarea{min-height:70px}.row{display:flex;gap:12px}.row>div{flex:1}
    .chips{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px}
    .chips button{border:1px solid #16a34a;background:#fff;color:#166534;padding:8px 14px;border-radius:999px;font-weight:600;cursor:pointer;font-size:14px}
    .chips button:hover,.chips button.on{background:#16a34a;color:#fff}
    .methods{display:flex;gap:10px;margin-top:6px}.methods label{flex:1;margin:0;border:2px solid #e5e7eb;border-radius:12px;padding:14px;cursor:pointer;font-weight:600;text-align:center}
    .methods input{display:none}.methods input:checked+span{color:#14532d}.methods label:has(input:checked){border-color:#16a34a;background:#f0fdf4}
    .bank{background:#fff7ed;border-left:4px solid #f59e0b;border-radius:8px;padding:14px 16px;margin-top:14px;white-space:pre-line;font-size:15px}
    .btn{display:block;width:100%;margin-top:22px;padding:15px;border:0;border-radius:12px;background:linear-gradient(135deg,#16a34a,#14532d);color:#fff;font-size:17px;font-weight:700;cursor:pointer}
    .err{background:#fef2f2;border:1px solid #fecaca;color:#991b1b;border-radius:10px;padding:12px 16px;margin-bottom:12px}.err p{margin:2px 0}
    .steps{background:#f0fdf4;border:1px solid #bbf7d0;border-radius:12px;margin:0 0 6px;padding:14px 14px 14px 36px;font-size:14px;line-height:1.5}.steps li{margin:3px 0}
    .h{margin:26px 0 0;font-size:16px;color:#14532d;border-bottom:2px solid #dcfce7;padding-bottom:6px}
    .hp{position:absolute;left:-9999px}.note{font-size:13px;color:#6b7280;margin-top:14px;text-align:center}
    .rcpt{border:2px dashed #16a34a;border-radius:12px;padding:20px;margin:18px 0}.rcpt table{width:100%;border-collapse:collapse}.rcpt td{padding:7px 0;border-bottom:1px solid #eee}.rcpt td:last-child{text-align:right;font-weight:600}
    @media print{body{background:#fff}.noprint{display:none}.ahdon{box-shadow:none}}
    </style>';
}

function ahdon_form_html($errors = array(), $old = array()) {
    $card = ahdon_card_enabled();
    $bank = ahdon_bank_details();
    $v = function ($k, $d = '') use ($old) { return esc_attr($old[$k] ?? $d); };
    $method = $old['method'] ?? ($card ? 'card' : 'bank');
    if (!$card) $method = 'bank';
    if ($bank === '') $method = 'card';
    $both = ($card && $bank !== '');
    ob_start(); ?>
    <div class="ahdon">
      <h1>Make a Donation</h1>
      <p class="sub">Support the education of children at <?php echo esc_html(get_bloginfo('name')); ?>. No account needed.</p>
      <?php if ($errors): ?><div class="err"><?php foreach ($errors as $e) echo '<p>' . esc_html($e) . '</p>'; ?></div><?php endif; ?>
      <?php if (!$card && $bank === ''): ?>
        <div class="err">Online donations are not available right now. Please contact the school.</div>
      <?php else: ?>

      <ol class="steps" id="ahdon_steps">
        <li><b>Fill in your details</b> and the amount below.</li>
        <li class="s-bank"><b>Transfer the amount</b> to our account shown in Step 2 (bank, JazzCash, Easypaisa etc.).</li>
        <li class="s-bank"><b>Upload your payment receipt</b> (screenshot, photo or PDF) and press <i>Submit Donation</i>.</li>
        <li class="s-card"><b>Press Pay Now</b> and complete the payment on the secure Bank Alfalah page.</li>
        <li><b>Done.</b> <span class="s-bank">We verify your transfer and email you a confirmation receipt.</span><span class="s-card">Your receipt is shown and emailed instantly.</span></li>
      </ol>

      <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(home_url('/' . AHDON_SLUG . '/')); ?>">
        <?php wp_nonce_field('ahdon_submit', 'ahdon_nonce'); ?>
        <input type="hidden" name="ahdon_submit" value="1">
        <input class="hp" type="text" name="ahdon_website" tabindex="-1" autocomplete="off">

        <h3 class="h">Step 1 — Your details</h3>
        <label for="ahdon_amount">Amount (PKR)</label>
        <input id="ahdon_amount" type="number" name="amount" min="<?php echo AHDON_MIN; ?>" max="<?php echo AHDON_MAX; ?>" step="1" required value="<?php echo $v('amount'); ?>" placeholder="e.g. 5000">
        <div class="chips"><?php foreach (array(1000, 2500, 5000, 10000, 25000) as $p): ?><button type="button" data-amt="<?php echo $p; ?>">Rs <?php echo number_format($p); ?></button><?php endforeach; ?></div>

        <label>Purpose</label>
        <select name="purpose"><?php foreach (ahdon_purposes() as $k => $l): ?><option value="<?php echo esc_attr($k); ?>" <?php selected($old['purpose'] ?? 'general', $k); ?>><?php echo esc_html($l); ?></option><?php endforeach; ?></select>

        <label for="dn">Full name</label><input id="dn" type="text" name="donor_name" required value="<?php echo $v('donor_name'); ?>">
        <div class="row">
          <div><label for="de">Email (for receipt)</label><input id="de" type="email" name="donor_email" required value="<?php echo $v('donor_email'); ?>"></div>
          <div><label for="dp">Phone (optional)</label><input id="dp" type="text" name="donor_phone" value="<?php echo $v('donor_phone'); ?>"></div>
        </div>
        <label for="dc">Country (optional)</label><input id="dc" type="text" name="donor_country" value="<?php echo $v('donor_country'); ?>">
        <label for="dm">Message (optional)</label><textarea id="dm" name="donor_message"><?php echo esc_textarea($old['donor_message'] ?? ''); ?></textarea>

        <?php if ($both): ?>
        <h3 class="h">How would you like to pay?</h3>
        <div class="methods">
          <label><input type="radio" name="method" value="card" <?php checked($method, 'card'); ?>><span>💳 Debit / Credit Card</span></label>
          <label><input type="radio" name="method" value="bank" <?php checked($method, 'bank'); ?>><span>🏦 Bank / Wallet Transfer</span></label>
        </div>
        <?php else: ?>
        <input type="hidden" name="method" value="<?php echo esc_attr($method); ?>">
        <?php endif; ?>

        <?php if ($bank !== ''): ?>
        <div id="bankbox" style="display:<?php echo $both ? 'none' : 'block'; ?>">
          <h3 class="h">Step 2 — Transfer the amount to this account</h3>
          <div class="bank"><?php echo esc_html($bank); ?></div>
          <p class="note" style="text-align:left">Please transfer the <b>same amount</b> you entered above, then continue to Step 3.</p>
          <h3 class="h">Step 3 — Upload your receipt</h3>
          <label for="bt">Transaction / reference no. (optional)</label><input id="bt" type="text" name="bank_txn" value="<?php echo $v('bank_txn'); ?>">
          <label for="rc">Payment receipt (JPG, PNG or PDF, max 5 MB) <span style="color:#b91c1c">*</span></label><input id="rc" type="file" name="receipt" accept="image/jpeg,image/png,application/pdf">
        </div>
        <?php endif; ?>

        <button class="btn" type="submit" id="ahdon_btn">Continue</button>
        <?php if ($card): ?><p class="note s-card">🔒 Card payments are processed securely by Bank Alfalah. We never see or store your card details.</p><?php endif; ?>
      </form>
      <script>
      (function(){
        var f=document.currentScript.previousElementSibling, amt=f.querySelector('#ahdon_amount');
        f.querySelectorAll('.chips button').forEach(function(b){b.onclick=function(){amt.value=b.dataset.amt;f.querySelectorAll('.chips button').forEach(function(x){x.classList.remove('on')});b.classList.add('on');}});
        var box=f.querySelector('#bankbox'), btn=f.querySelector('#ahdon_btn'), rc=f.querySelector('#rc'), st=document.getElementById('ahdon_steps');
        function sync(){
          var el=f.querySelector('input[name=method]:checked')||f.querySelector('input[name=method]');
          var m=el?el.value:'';
          if(box)box.style.display=(m==='bank')?'block':'none';
          if(rc)rc.required=(m==='bank');
          btn.textContent=(m==='bank')?'Submit Donation':'Pay Now';
          st.querySelectorAll('.s-bank').forEach(function(e){e.style.display=(m==='bank')?'':'none'});
          st.querySelectorAll('.s-card').forEach(function(e){e.style.display=(m==='card')?'':'none'});
          f.querySelectorAll('.s-card').forEach(function(e){e.style.display=(m==='card')?'':'none'});
        }
        f.querySelectorAll('input[name=method]').forEach(function(r){r.onchange=sync});sync();
      })();
      </script>
      <?php endif; ?>
    </div>
    <?php return ob_get_clean();
}

function ahdon_find_by_token($token) {
    if ($token === '') return 0;
    $q = get_posts(array('post_type' => 'donation', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids',
                         'meta_key' => 'access_token', 'meta_value' => $token));
    return $q ? (int) $q[0] : 0;
}

function ahdon_result_html($result, $token) {
    $id = ahdon_find_by_token($token);
    $home = esc_url(home_url('/' . AHDON_SLUG . '/'));
    if (!$id) return '<div class="ahdon"><h1>Donation not found</h1><p class="sub"><a href="' . $home . '">Make a donation</a></p></div>';

    $status = get_post_meta($id, 'verification_status', true);
    $amount = (int) get_post_meta($id, 'amount', true);
    ob_start(); ?>
    <div class="ahdon">
    <?php if ($status === 'approved'): ?>
        <h1>JazakAllahu Khairan 🤲</h1>
        <p class="sub">Your donation was received. A receipt has been emailed to you.</p>
        <div class="rcpt"><table>
          <tr><td>Receipt No</td><td><?php echo esc_html(ahdon_receipt_no($id)); ?></td></tr>
          <tr><td>Donor</td><td><?php echo esc_html(get_post_meta($id, 'donor_name', true)); ?></td></tr>
          <tr><td>Amount</td><td>PKR <?php echo number_format($amount); ?></td></tr>
          <tr><td>Purpose</td><td><?php echo esc_html(ahdon_purposes()[get_post_meta($id, 'purpose', true)] ?? 'General'); ?></td></tr>
          <tr><td>Date</td><td><?php echo esc_html(get_post_meta($id, 'paid_at', true)); ?></td></tr>
          <tr><td>Transaction ID</td><td><?php echo esc_html(get_post_meta($id, 'transaction_id', true) ?: '—'); ?></td></tr>
        </table></div>
        <button class="btn noprint" onclick="window.print()">Print / Save receipt</button>
    <?php elseif ($status === 'pending'): ?>
        <h1>Receipt received ✅</h1>
        <p class="sub">Thank you! Your reference is <b><?php echo esc_html(ahdon_receipt_no($id)); ?></b>.</p>
        <ol class="steps"><li>Our team checks your transfer against our account.</li><li>Once verified, we email your confirmation receipt to <b><?php echo esc_html(get_post_meta($id, 'donor_email', true)); ?></b>.</li><li>Verification usually takes 1–2 working days. Contact the school with your reference if you don't hear back.</li></ol>
    <?php elseif ($status === 'rejected'): ?>
        <h1>Donation could not be verified</h1>
        <p class="sub">We could not verify this transfer. Please contact the school with your reference <?php echo esc_html(ahdon_receipt_no($id)); ?>.</p>
    <?php else: ?>
        <h1>Payment not completed</h1>
        <p class="sub">Your card payment was not completed and you have not been charged. You can try again.</p>
        <a class="btn noprint" style="text-align:center;text-decoration:none" href="<?php echo esc_url(home_url('/alfalah-pay/?donation=' . $id . '&t=' . $token)); ?>">Retry card payment</a>
    <?php endif; ?>
    <p class="note noprint"><a href="<?php echo $home; ?>">← Make another donation</a></p>
    </div>
    <?php return ob_get_clean();
}

/* ============================================================================
 * 7. ADMIN: list columns, review metabox, verify/reject, settings
 * ========================================================================== */

add_filter('manage_donation_posts_columns', function () {
    return array('cb' => '<input type="checkbox">', 'title' => 'Donor', 'amt' => 'Amount', 'purpose' => 'Purpose',
                 'method' => 'Method', 'stat' => 'Status', 'date' => 'Date');
});
add_action('manage_donation_posts_custom_column', function ($col, $id) {
    switch ($col) {
        case 'amt':     echo 'PKR ' . number_format((int) get_post_meta($id, 'amount', true)); break;
        case 'purpose': echo esc_html(get_post_meta($id, 'purpose', true)); break;
        case 'method':  echo esc_html(get_post_meta($id, 'payment_method', true) === 'bank_transfer' ? 'Bank transfer' : 'Card'); break;
        case 'stat':
            $map = array('approved' => '✅ Received', 'pending' => '⏳ Awaiting verification', 'pending_gateway' => '… Card not completed', 'rejected' => '❌ Rejected');
            $s = get_post_meta($id, 'verification_status', true);
            echo esc_html($map[$s] ?? $s); break;
    }
}, 10, 2);

add_action('add_meta_boxes', function () {
    add_meta_box('ahdon_review', 'Donation details', 'ahdon_metabox', 'donation', 'normal', 'high');
});

function ahdon_metabox($post) {
    $g = function ($k) use ($post) { return get_post_meta($post->ID, $k, true); };
    $status = $g('verification_status');
    echo '<table class="form-table"><tbody>';
    $rows = array(
        'Receipt No' => ahdon_receipt_no($post->ID), 'Donor' => $g('donor_name'), 'Email' => $g('donor_email'),
        'Phone' => $g('donor_phone'), 'Country' => $g('donor_country'),
        'Amount' => 'PKR ' . number_format((int) $g('amount')), 'Purpose' => $g('purpose'),
        'Method' => $g('payment_method'), 'Status' => $status, 'Transaction ID' => $g('transaction_id'),
        'Gateway status' => $g('gateway_status'), 'Message' => $g('donor_message'), 'Submitted' => $g('submission_date'),
    );
    foreach ($rows as $k => $v) echo '<tr><th>' . esc_html($k) . '</th><td>' . esc_html((string) $v) . '</td></tr>';
    if ($g('receipt_url')) {
        echo '<tr><th>Uploaded receipt</th><td><a target="_blank" rel="noopener" href="' . esc_url($g('receipt_url')) . '">Open receipt</a></td></tr>';
    }
    echo '</tbody></table>';

    if ($g('payment_method') === 'bank_transfer' && $status === 'pending') {
        foreach (array('verify' => array('Verify &amp; mark received', 'primary'), 'reject' => array('Reject', 'secondary')) as $act => $b) {
            $url = wp_nonce_url(admin_url('admin-post.php?action=ahdon_' . $act . '&id=' . $post->ID), 'ahdon_' . $act . $post->ID);
            echo '<a class="button button-' . $b[1] . '" style="margin-right:8px" href="' . esc_url($url) . '">' . $b[0] . '</a>';
        }
    }
}

foreach (array('verify', 'reject') as $act) {
    add_action('admin_post_ahdon_' . $act, function () use ($act) {
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if (!current_user_can('manage_options') || !$id || get_post_type($id) !== 'donation'
            || !wp_verify_nonce($_GET['_wpnonce'] ?? '', 'ahdon_' . $act . $id)) {
            wp_die('Not allowed.');
        }
        if ($act === 'verify') {
            update_post_meta($id, 'verified_by', get_current_user_id());
            update_post_meta($id, 'gateway_status', 'manual_verified');
            ahdon_activate($id, (string) get_post_meta($id, 'transaction_id', true));
        } else {
            update_post_meta($id, 'verification_status', 'rejected');
        }
        wp_safe_redirect(admin_url('post.php?post=' . $id . '&action=edit'));
        exit;
    });
}

add_action('admin_menu', function () {
    add_submenu_page('edit.php?post_type=donation', 'Donation Settings', 'Settings', 'manage_options', 'ahdon-settings', function () {
        if (isset($_POST['ahdon_bank_details']) && check_admin_referer('ahdon_settings')) {
            update_option('ahdon_bank_details', sanitize_textarea_field(wp_unslash($_POST['ahdon_bank_details'])));
            echo '<div class="notice notice-success"><p>Saved.</p></div>';
        }
        $link = home_url('/' . AHDON_SLUG . '/');
        echo '<div class="wrap"><h1>Donation Settings</h1>';
        echo '<p><strong>Public donation link:</strong> <a href="' . esc_url($link) . '" target="_blank">' . esc_html($link) . '</a><br>'
           . 'Also available as shortcode <code>[alhuffaz_donate]</code>. Card payments need the Alfa Gateway enabled.</p>';
        echo '<form method="post">'; wp_nonce_field('ahdon_settings');
        echo '<h2>Bank transfer details (shown to donors)</h2><p>Leave empty to hide the bank-transfer option.</p>';
        echo '<textarea name="ahdon_bank_details" rows="7" class="large-text" placeholder="Bank Name: ...&#10;Account Title: ...&#10;Account No / IBAN: ...&#10;Branch: ...">'
           . esc_textarea(ahdon_bank_details()) . '</textarea>';
        submit_button('Save');
        echo '</form></div>';
    });
});
