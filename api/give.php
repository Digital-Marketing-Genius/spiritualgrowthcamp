<?php
/**
 * POST /api/give.php  Starts Stripe Checkout for a gift or a sponsorship.
 * Body (JSON):
 *   { "type": "gift", "frequency": "monthly"|"once", "amount": 100 }         amount in whole USD
 *   { "type": "sponsor", "programme": "bootcamp", "mode": "place", "places": 1,
 *     "sponsee_name": "...", "sponsee_email": "...", "note": "..." }         full places (Bootcamp, $50 each)
 *   { "type": "sponsor", "programme": "prayer", "mode": "amount", "amount": 50, "note": "..." }
 * Returns { "url": "https://checkout.stripe.com/..." }. Thank-you emails are sent by the webhook.
 */
require __DIR__ . '/_lib.php';

sgc_require_same_origin_post();
$in = sgc_read_json_body();
$site = rtrim(sgc_config()['site_url'], '/');

// Programmes people can sponsor. 'place' is the full cost of one place in cents (null: no fee, amount only).
const SGC_SPONSOR_PROGRAMMES = [
    'bootcamp'  => ['name' => 'Spiritual Growth Bootcamp', 'place' => 5000],
    'prayer'    => ['name' => 'School of Prayer', 'place' => null],
    'doctrine'  => ['name' => 'School of Doctrine', 'place' => null],
    'prophetic' => ['name' => 'Prophetic School', 'place' => null],
    'missions'  => ['name' => 'Missions & Apologetics', 'place' => null],
    'spirit'    => ['name' => 'School of the Spirit', 'place' => null],
    'any'       => ['name' => 'Where it is needed most', 'place' => null],
];

function give_amount($v): int {
    $usd = is_numeric($v) ? round((float)$v, 2) : 0;
    if ($usd < 5) sgc_json(['error' => 'The smallest gift we can accept online is $5.'], 400);
    if ($usd > 25000) sgc_json(['error' => 'For gifts over $25,000, please write to hello@spiritualgrowthcamp.com.'], 400);
    return (int)round($usd * 100);
}
function give_clip($v, int $max): string { return mb_substr(trim(preg_replace('/\s+/', ' ', (string)$v)), 0, $max); }

$type = (string)($in['type'] ?? '');
$common = [
    'submit_type' => null,
    'cancel_url' => $site . '/give?canceled=1',
    'allow_promotion_codes' => false,
];

try {
    if ($type === 'gift') {
        $monthly = ($in['frequency'] ?? '') === 'monthly';
        $cents = give_amount($in['amount'] ?? 0);
        $product = ['name' => $monthly ? 'Monthly gift to the School of Spiritual Growth' : 'Gift to the School of Spiritual Growth', 'tax_code' => 'txcd_00000000'];
        $meta = ['flow' => 'give', 'frequency' => $monthly ? 'monthly' : 'once'];
        $price = ['currency' => 'usd', 'unit_amount' => $cents, 'product_data' => $product];
        if ($monthly) {
            $price['recurring'] = ['interval' => 'month'];
            $params = ['mode' => 'subscription', 'line_items' => [['price_data' => $price, 'quantity' => 1]],
                       'metadata' => $meta, 'subscription_data' => ['metadata' => $meta, 'description' => 'Monthly gift to the School of Spiritual Growth']];
        } else {
            $params = ['mode' => 'payment', 'submit_type' => 'donate', 'customer_creation' => 'always',
                       'line_items' => [['price_data' => $price, 'quantity' => 1]], 'metadata' => $meta,
                       'payment_intent_data' => ['description' => 'Gift to the School of Spiritual Growth', 'metadata' => $meta]];
        }
    } elseif ($type === 'sponsor') {
        $key = (string)($in['programme'] ?? '');
        $prog = SGC_SPONSOR_PROGRAMMES[$key] ?? null;
        if (!$prog) sgc_json(['error' => 'Please choose a programme to sponsor.'], 400);
        $mode = ($in['mode'] ?? '') === 'place' && $prog['place'] ? 'place' : 'amount';
        $note = give_clip($in['note'] ?? '', 400);
        $meta = ['flow' => 'sponsor', 'programme' => $key, 'programme_name' => $prog['name'], 'mode' => $mode];
        if ($note !== '') $meta['note'] = $note;
        if ($mode === 'place') {
            $places = max(1, min(20, (int)($in['places'] ?? 1)));
            $sName = give_clip($in['sponsee_name'] ?? '', 120);
            $sEmail = give_clip($in['sponsee_email'] ?? '', 160);
            if ($sEmail !== '' && !filter_var($sEmail, FILTER_VALIDATE_EMAIL)) sgc_json(['error' => "Please check the email address of the person you are sponsoring."], 400);
            if ($sName !== '') $meta['sponsee_name'] = $sName;
            if ($sEmail !== '') $meta['sponsee_email'] = $sEmail;
            $meta['places'] = (string)$places;
            $line = ['quantity' => $places, 'price_data' => ['currency' => 'usd', 'unit_amount' => $prog['place'],
                'product_data' => ['name' => 'Sponsored place: ' . $prog['name'], 'tax_code' => 'txcd_00000000',
                    'description' => $sName !== '' ? 'For ' . $sName : 'For a student who needs support']]];
        } else {
            $cents = give_amount($in['amount'] ?? 0);
            $line = ['quantity' => 1, 'price_data' => ['currency' => 'usd', 'unit_amount' => $cents,
                'product_data' => ['name' => 'Sponsorship fund: ' . $prog['name'], 'tax_code' => 'txcd_00000000']]];
        }
        $params = ['mode' => 'payment', 'submit_type' => 'donate', 'customer_creation' => 'always', 'line_items' => [$line],
                   'metadata' => $meta, 'payment_intent_data' => ['description' => 'Sponsorship: ' . $prog['name'], 'metadata' => $meta]];
    } else {
        sgc_json(['error' => 'Please choose how you would like to give.'], 400);
    }

    $params = array_filter(array_replace($common, $params), function ($v) { return $v !== null; });
    $p = sgc_checkout_params($params);
    unset($p['automatic_tax']); // gifts are not taxable sales
    $session = stripe_request('POST', 'checkout/sessions', $p);
    sgc_json(['url' => $session['url']]);
} catch (Throwable $e) {
    sgc_log('give', 'Create session failed: ' . $e->getMessage(), ['type' => $type]);
    sgc_json(['error' => 'We could not start the payment. Please try again in a moment.'], 502);
}
