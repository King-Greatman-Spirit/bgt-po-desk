<?php
declare(strict_types=1);

/**
 * Price analysis, scoring, recommendation and approval sign-off.
 *
 * Scoring is deliberately transparent and configurable in Settings:
 *   price      (lowest total = 100)
 *   delivery   (fastest lead time = 100)
 *   response   (fastest reply after the RFQ was sent = 100)
 *   payment    (longer payment terms score higher, 30+ days = 100)
 *   financial  (manual 1-5 rating of financial capacity)
 * Weights are normalised, so only their ratio matters.
 *
 * The result is decision support. A person recommends (typed signature),
 * a different person approves or declines (typed signature). No award or
 * purchase order is created automatically.
 */

function score_weights(): array
{
    $defaults = ['price' => 45, 'delivery' => 20, 'response' => 10, 'payment' => 10, 'financial' => 15];
    $weights = [];
    foreach ($defaults as $key => $default) {
        $raw = trim((string) setting('score_weight_' . $key, (string) $default));
        $weights[$key] = is_numeric($raw) ? max(0, min(100, (int) round((float) $raw))) : $default;
    }
    if (array_sum($weights) <= 0) {
        $weights = $defaults;
    }
    return $weights;
}

function analysis_response_hours(array $recipient, array $replies): ?float
{
    $sentAt = (string) ($recipient['sent_at'] ?? '');
    $sentTs = $sentAt !== '' ? strtotime($sentAt) : false;
    if ($sentTs === false) {
        return null;
    }
    $first = null;
    foreach ($replies as $reply) {
        $ts = strtotime((string) ($reply['received_at'] ?? ''));
        if ($ts !== false && ($first === null || $ts < $first)) {
            $first = $ts;
        }
    }
    if ($first === null) {
        return null;
    }
    return round(max(0, $first - $sentTs) / 3600, 2);
}

function analysis_item_key(string $description): string
{
    $key = strtolower(trim($description));
    $key = preg_replace('/[^a-z0-9]+/', ' ', $key) ?? $key;
    return trim(preg_replace('/\s+/', ' ', $key) ?? $key);
}

/**
 * Line items grouped across vendors by description, so the analysis can
 * compare each item side by side. Returns ['items' => [key => ['label']],
 * 'cells' => [vendor_id => [key => [item, ...]]]].
 */
function analysis_item_matrix(array $vendors): array
{
    $items = [];
    $cells = [];
    foreach ($vendors as $vendor) {
        $vid = (int) $vendor['vendor_id'];
        foreach ((array) ($vendor['items'] ?? []) as $item) {
            $label = trim((string) ($item['description'] ?? ''));
            $key = analysis_item_key($label);
            if ($key === '') {
                continue;
            }
            if (!isset($items[$key])) {
                $items[$key] = ['key' => $key, 'label' => $label];
            }
            $cells[$vid][$key][] = $item;
        }
    }
    return ['items' => $items, 'cells' => $cells];
}

function rfq_analysis(int $rfqId): array
{
    $pdo = getDB();
    $stmt = $pdo->prepare('SELECT * FROM rfqs WHERE id = ?');
    $stmt->execute([$rfqId]);
    $rfq = $stmt->fetch();
    if (!$rfq) {
        return [
            'rfq' => null, 'vendors' => [], 'weights' => score_weights(), 'summary' => [],
            'decision' => null, 'activity' => [], 'item_matrix' => ['items' => [], 'cells' => []],
        ];
    }

    $stmt = $pdo->prepare(
        'SELECT rv.*, v.code AS vendor_code, v.name AS vendor_name, v.email AS vendor_email, v.is_active AS vendor_active
           FROM rfq_vendors rv
           JOIN vendors v ON v.id = rv.vendor_id
          WHERE rv.rfq_id = ?
       ORDER BY v.name, rv.id'
    );
    $stmt->execute([$rfqId]);
    $recipients = $stmt->fetchAll();

    $stmt = $pdo->prepare(
        'SELECT rp.*, v.name AS vendor_name
           FROM rfq_replies rp
      LEFT JOIN vendors v ON v.id = rp.vendor_id
          WHERE rp.rfq_id = ?
       ORDER BY rp.received_at DESC, rp.id DESC'
    );
    $stmt->execute([$rfqId]);
    $repliesByVendor = [];
    foreach ($stmt->fetchAll() as $reply) {
        $vid = (int) ($reply['vendor_id'] ?? 0);
        if ($vid > 0) {
            $repliesByVendor[$vid][] = $reply;
        }
    }

    $quotes = rfq_latest_quotes($rfqId);

    $itemsByQuote = [];
    $stmt = $pdo->prepare(
        'SELECT qi.* FROM rfq_quote_items qi
           JOIN rfq_quotes q ON q.id = qi.quote_id
          WHERE q.rfq_id = ?
       ORDER BY qi.quote_id, qi.position, qi.id'
    );
    $stmt->execute([$rfqId]);
    foreach ($stmt->fetchAll() as $item) {
        $itemsByQuote[(int) $item['quote_id']][] = $item;
    }

    $weights = score_weights();
    $weightTotal = max(1, array_sum($weights));
    $defaultCurrency = strtoupper(trim((string) setting('analysis_default_currency', 'NGN'))) ?: 'NGN';
    $vendors = [];

    foreach ($recipients as $recipient) {
        $vid = (int) $recipient['vendor_id'];
        $vendorReplies = $repliesByVendor[$vid] ?? [];
        $quote = $quotes[$vid] ?? null;
        $quoteId = $quote ? (int) $quote['id'] : 0;
        $items = $quoteId ? ($itemsByQuote[$quoteId] ?? []) : [];

        $total = null;
        $subtotal = null;
        $taxAmount = null;
        if ($quote) {
            if ($quote['total'] !== null && $quote['total'] !== '' && (float) $quote['total'] > 0) {
                $total = round((float) $quote['total'], 2);
            }
            if ($quote['subtotal'] !== null && $quote['subtotal'] !== '') {
                $subtotal = round((float) $quote['subtotal'], 2);
            }
            if ($quote['tax_amount'] !== null && $quote['tax_amount'] !== '') {
                $taxAmount = round((float) $quote['tax_amount'], 2);
            }
        }
        $currency = $quote ? strtoupper(trim((string) $quote['currency'])) : '';
        if ($currency === '') {
            $currency = $defaultCurrency;
        }
        $rating = null;
        if ($quote && $quote['financial_rating'] !== null && $quote['financial_rating'] !== '') {
            $r = (int) $quote['financial_rating'];
            $rating = $r >= 1 && $r <= 5 ? $r : null;
        }

        $vendors[$vid] = [
            'vendor_id'        => $vid,
            'vendor_name'      => (string) $recipient['vendor_name'],
            'vendor_code'      => (string) $recipient['vendor_code'],
            'recipient'        => $recipient,
            'rv_id'            => (int) $recipient['id'],
            'delivery_status'  => (string) $recipient['status'],
            'sent_at'          => $recipient['sent_at'] ? (string) $recipient['sent_at'] : null,
            'replies'          => $vendorReplies,
            'reply_count'      => count($vendorReplies),
            'latest_reply'     => $vendorReplies[0] ?? null,
            'first_reply_at'   => $vendorReplies ? (string) end($vendorReplies)['received_at'] : null,
            'response_hours'   => analysis_response_hours($recipient, $vendorReplies),
            'replied'          => count($vendorReplies) > 0,
            'quote'            => $quote,
            'quote_id'         => $quoteId,
            'quote_status'     => $quote ? (string) $quote['status'] : null,
            'has_quote'        => $quote !== null,
            'confirmed'        => $quote && $quote['status'] === 'confirmed',
            'items'            => $items,
            'currency'         => $currency,
            'total'            => $total,
            'subtotal'         => $subtotal,
            'tax_amount'       => $taxAmount,
            'quote_ref'        => $quote ? (string) ($quote['quote_ref'] ?? '') : '',
            'delivery_days'    => $quote && $quote['delivery_days'] !== null && $quote['delivery_days'] !== '' ? (int) $quote['delivery_days'] : null,
            'delivery_text'    => $quote ? (string) ($quote['delivery_text'] ?? '') : '',
            'payment_days'     => $quote && $quote['payment_days'] !== null && $quote['payment_days'] !== '' ? (int) $quote['payment_days'] : null,
            'payment_terms'    => $quote ? (string) ($quote['payment_terms'] ?? '') : '',
            'validity_days'    => $quote && $quote['validity_days'] !== null && $quote['validity_days'] !== '' ? (int) $quote['validity_days'] : null,
            'validity_text'    => $quote ? (string) ($quote['validity_text'] ?? '') : '',
            'financial_rating' => $rating,
            'financial_notes'  => $quote ? (string) ($quote['financial_notes'] ?? '') : '',
            'notes'            => $quote ? (string) ($quote['notes'] ?? '') : '',
            'scores'           => ['price' => 0.0, 'delivery' => 0.0, 'response' => 0.0, 'payment' => 0.0, 'financial' => 0.0],
            'weighted'         => 0.0,
            'rank'             => null,
            'flags'            => [],
            'missing'          => [],
        ];
    }

    /* Best (lowest) values used as the 100-point anchors. */
    $minByCurrency = [];
    $currencies = [];
    $minDelivery = null;
    $minResponse = null;
    foreach ($vendors as $vendor) {
        if ($vendor['has_quote']) {
            $currencies[$vendor['currency']] = true;
        }
        if ($vendor['total'] !== null) {
            $cur = $vendor['currency'];
            $minByCurrency[$cur] = isset($minByCurrency[$cur]) ? min($minByCurrency[$cur], $vendor['total']) : $vendor['total'];
        }
        if ($vendor['delivery_days'] !== null) {
            $minDelivery = $minDelivery === null ? $vendor['delivery_days'] : min($minDelivery, $vendor['delivery_days']);
        }
        if ($vendor['response_hours'] !== null) {
            $minResponse = $minResponse === null ? $vendor['response_hours'] : min($minResponse, $vendor['response_hours']);
        }
    }
    $mixedCurrency = count($currencies) > 1;

    foreach ($vendors as &$vendor) {
        $scores = ['price' => 0.0, 'delivery' => 0.0, 'response' => 0.0, 'payment' => 0.0, 'financial' => 0.0];
        $missing = [];

        if ($vendor['total'] !== null && isset($minByCurrency[$vendor['currency']])) {
            $min = $minByCurrency[$vendor['currency']];
            $scores['price'] = $min > 0 ? round($min / $vendor['total'] * 100, 2) : 0.0;
        } else {
            $missing[] = 'price';
        }

        if ($vendor['delivery_days'] !== null && $minDelivery !== null) {
            $scores['delivery'] = round(($minDelivery + 1) / ($vendor['delivery_days'] + 1) * 100, 2);
        } else {
            $missing[] = 'delivery';
        }

        if ($vendor['response_hours'] !== null && $minResponse !== null) {
            $scores['response'] = round(($minResponse + 1) / ($vendor['response_hours'] + 1) * 100, 2);
        } else {
            $missing[] = 'response';
        }

        if ($vendor['payment_days'] !== null) {
            $scores['payment'] = round(min(100, max(0, $vendor['payment_days']) / 30 * 100), 2);
        } else {
            $missing[] = 'payment';
        }

        if ($vendor['financial_rating'] !== null) {
            $scores['financial'] = round(min(100, $vendor['financial_rating'] * 20), 2);
        } else {
            $missing[] = 'financial';
        }

        $weighted = 0.0;
        foreach ($scores as $key => $score) {
            $weighted += $score * ($weights[$key] ?? 0);
        }
        $weighted = round($weighted / $weightTotal, 2);

        $flags = [];
        if ($vendor['total'] !== null && isset($minByCurrency[$vendor['currency']])
            && abs($vendor['total'] - $minByCurrency[$vendor['currency']]) < 0.005) {
            $flags[] = $mixedCurrency ? 'Lowest in ' . $vendor['currency'] : 'Lowest price';
        }
        if (!$vendor['has_quote']) {
            if ($vendor['replied']) {
                $flags[] = 'Replied — no quote captured yet';
            } elseif ($vendor['delivery_status'] === 'sent') {
                $flags[] = 'No reply yet';
            } elseif ($vendor['delivery_status'] === 'pending') {
                $flags[] = 'Invitation not sent yet';
            } elseif ($vendor['delivery_status'] === 'failed') {
                $flags[] = 'Invitation failed';
            }
        } elseif ($vendor['quote_status'] !== 'confirmed') {
            $flags[] = 'Quote not confirmed';
        }

        if ($vendor['has_quote'] && $missing) {
            $labels = ['price' => 'total', 'delivery' => 'delivery time', 'response' => 'sent/reply time',
                'payment' => 'payment terms', 'financial' => 'financial rating'];
            $flags[] = 'Missing: ' . implode(', ', array_map(static fn(string $k): string => $labels[$k] ?? $k, $missing));
        }

        $vendor['scores'] = $scores;
        $vendor['weighted'] = $weighted;
        $vendor['missing'] = $missing;
        $vendor['flags'] = $flags;
    }
    unset($vendor);

    /* Rank quotes by evaluated score; lowest total then fastest delivery break ties. */
    $rankIds = array_values(array_filter(array_map(
        static fn(array $v): ?int => $v['has_quote'] ? (int) $v['vendor_id'] : null,
        $vendors
    )));
    usort($rankIds, static function (int $a, int $b) use ($vendors): int {
        $va = $vendors[$a];
        $vb = $vendors[$b];
        $cmp = $vb['weighted'] <=> $va['weighted'];
        if ($cmp !== 0) {
            return $cmp;
        }
        $cmp = ($va['total'] ?? PHP_FLOAT_MAX) <=> ($vb['total'] ?? PHP_FLOAT_MAX);
        if ($cmp !== 0) {
            return $cmp;
        }
        $cmp = ($va['delivery_days'] ?? PHP_INT_MAX) <=> ($vb['delivery_days'] ?? PHP_INT_MAX);
        if ($cmp !== 0) {
            return $cmp;
        }
        return strcasecmp($va['vendor_name'], $vb['vendor_name']);
    });
    foreach ($rankIds as $index => $vid) {
        $vendors[$vid]['rank'] = $index + 1;
    }

    /* "Lowest price" is only unambiguous in a single currency; per-currency map kept too. */
    $lowestByCurrency = [];
    foreach ($vendors as $vendor) {
        if ($vendor['total'] === null) {
            continue;
        }
        $cur = $vendor['currency'];
        if (!isset($lowestByCurrency[$cur]) || $vendor['total'] < $vendors[$lowestByCurrency[$cur]]['total']) {
            $lowestByCurrency[$cur] = (int) $vendor['vendor_id'];
        }
    }
    $lowestVendorId = !$mixedCurrency && count($lowestByCurrency) === 1 ? (int) reset($lowestByCurrency) : null;
    $bestVendorId = $rankIds[0] ?? null;

    /* Headline counts */
    $summary = [
        'total' => count($vendors), 'sent' => 0, 'pending' => 0, 'failed' => 0,
        'replied' => 0, 'awaiting_reply' => 0, 'quoted' => 0, 'confirmed' => 0, 'drafts' => 0,
        'responded' => 0, 'response_rate' => 0,
        'mixed_currency' => $mixedCurrency, 'currencies' => array_keys($currencies),
        'best_vendor_id' => $bestVendorId, 'lowest_vendor_id' => $lowestVendorId,
        'lowest_by_currency' => $lowestByCurrency,
    ];
    foreach ($vendors as $vendor) {
        $status = $vendor['delivery_status'];
        if ($status === 'sent') {
            $summary['sent']++;
        } elseif ($status === 'pending') {
            $summary['pending']++;
        } elseif ($status === 'failed') {
            $summary['failed']++;
        }
        if ($vendor['replied']) {
            $summary['replied']++;
        }
        if ($status === 'sent' && !$vendor['replied']) {
            $summary['awaiting_reply']++;
        }
        if ($vendor['has_quote']) {
            $summary['quoted']++;
            if ($vendor['confirmed']) {
                $summary['confirmed']++;
            } else {
                $summary['drafts']++;
            }
        }
        if ($vendor['replied'] || $vendor['has_quote']) {
            $summary['responded']++;
        }
    }
    $summary['response_rate'] = $summary['sent'] > 0 ? (int) round($summary['replied'] / $summary['sent'] * 100) : 0;

    $vendorsById = [];
    foreach ($vendors as $vendor) {
        $vendorsById[(int) $vendor['vendor_id']] = $vendor;
    }

    return [
        'rfq'          => $rfq,
        'vendors'      => $vendors,
        'vendors_by_id'=> $vendorsById,
        'weights'      => $weights,
        'weight_total' => $weightTotal,
        'summary'      => $summary,
        'decision'     => decision_get($rfqId),
        'activity'     => rfq_activity($rfqId, 40),
        'item_matrix'  => analysis_item_matrix($vendors),
        'generated_at' => date('Y-m-d H:i:s'),
    ];
}

/* ------------------------------------------------------------
 * Recommendation and approval sign-off
 * ---------------------------------------------------------- */

function decision_get(int $rfqId): ?array
{
    $stmt = getDB()->prepare(
        'SELECT d.*, v.name AS recommended_vendor_name, v.code AS recommended_vendor_code,
                q.total AS recommended_total, q.currency AS recommended_currency
           FROM rfq_decisions d
      LEFT JOIN vendors v ON v.id = d.recommended_vendor_id
      LEFT JOIN rfq_quotes q ON q.id = d.recommended_quote_id
          WHERE d.rfq_id = ?'
    );
    $stmt->execute([$rfqId]);
    return $stmt->fetch() ?: null;
}

function decision_norm_name(string $name): string
{
    $name = trim(str_replace("\xC2\xA0", ' ', $name));
    return mb_strtolower(preg_replace('/\s+/u', ' ', $name) ?? $name);
}

function decision_signature_ok(string $signature, string $name): bool
{
    $sig = decision_norm_name($signature);
    $person = decision_norm_name($name);
    return mb_strlen($person) >= 2 && mb_strlen($sig) >= 2 && $sig === $person;
}

function decision_status_label(?string $status): string
{
    return match ((string) $status) {
        'recommended' => 'Awaiting approval',
        'approved'    => 'Approved — proceed with the normal PO process',
        'declined'    => 'Declined — revise the recommendation',
        default       => 'Not started',
    };
}

/** Save (or revise) the recommendation. Revising clears any earlier approval. */
function decision_recommend(int $rfqId, array $input, ?int $userId = null): array
{
    $pdo = getDB();
    $stmt = $pdo->prepare('SELECT id FROM rfqs WHERE id = ?');
    $stmt->execute([$rfqId]);
    if (!$stmt->fetch()) {
        return ['ok' => false, 'detail' => 'RFQ not found.'];
    }

    $vendorId = (int) ($input['recommended_vendor_id'] ?? $input['vendor_id'] ?? 0);
    $stmt = $pdo->prepare(
        'SELECT v.name FROM rfq_vendors rv JOIN vendors v ON v.id = rv.vendor_id
          WHERE rv.rfq_id = ? AND rv.vendor_id = ?'
    );
    $stmt->execute([$rfqId, $vendorId]);
    $vendorName = $stmt->fetchColumn();
    if ($vendorName === false) {
        return ['ok' => false, 'detail' => 'Choose a vendor invited on this RFQ.'];
    }

    $quote = quote_find_for_vendor($rfqId, $vendorId);
    if (!$quote) {
        return ['ok' => false, 'detail' => (string) $vendorName . ' has no quote yet. Capture and confirm it first.'];
    }
    if ($quote['status'] !== 'confirmed') {
        return ['ok' => false, 'detail' => 'Confirm ' . $vendorName . '\'s quote before recommending it.'];
    }
    if ((float) $quote['total'] <= 0) {
        return ['ok' => false, 'detail' => 'The selected quote needs a positive total.'];
    }

    $name = trim(str_replace("\xC2\xA0", ' ', (string) ($input['recommended_by_name'] ?? '')));
    $title = trim((string) ($input['recommended_by_title'] ?? ''));
    $note = mb_substr(trim((string) ($input['recommendation_note'] ?? '')), 0, 4000);
    $signature = trim(str_replace("\xC2\xA0", ' ', (string) ($input['recommendation_signature'] ?? '')));

    if (mb_strlen($name) < 2) {
        return ['ok' => false, 'detail' => 'Enter the recommending officer\'s full name.'];
    }
    if ($title === '') {
        return ['ok' => false, 'detail' => 'Enter the recommending officer\'s job title.'];
    }
    if (!decision_signature_ok($signature, $name)) {
        return ['ok' => false, 'detail' => 'The typed signature must match the recommending officer\'s name exactly.'];
    }

    $now = date('Y-m-d H:i:s');
    $existing = decision_get($rfqId);

    if ($existing) {
        $pdo->prepare(
            'UPDATE rfq_decisions
                SET status = ?, recommended_vendor_id = ?, recommended_quote_id = ?,
                    recommendation_note = ?, recommended_by_name = ?, recommended_by_title = ?,
                    recommended_by_user_id = ?, recommended_at = ?, recommendation_signature = ?,
                    approver_name = NULL, approver_title = NULL, approver_user_id = NULL,
                    approved_at = NULL, approval_decision = NULL, approval_note = NULL,
                    approval_signature = NULL, updated_at = ?
              WHERE rfq_id = ?'
        )->execute([
            'recommended', $vendorId, (int) $quote['id'], $note, $name, $title,
            $userId, $now, $signature, $now, $rfqId,
        ]);
    } else {
        $pdo->prepare(
            'INSERT INTO rfq_decisions
                (rfq_id, status, recommended_vendor_id, recommended_quote_id, recommendation_note,
                 recommended_by_name, recommended_by_title, recommended_by_user_id, recommended_at,
                 recommendation_signature, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $rfqId, 'recommended', $vendorId, (int) $quote['id'], $note,
            $name, $title, $userId, $now, $signature, $now,
        ]);
    }

    $currency = (string) $quote['currency'];
    log_rfq_activity(
        $rfqId,
        'recommendation_saved',
        'Recommendation signed by ' . $name . ' (' . $title . '): ' . $vendorName
            . ' — ' . $currency . ' ' . number_format((float) $quote['total'], 2)
            . ($existing && $existing['approval_decision'] ? ' · previous sign-off cleared' : ''),
        $userId
    );

    return [
        'ok' => true,
        'detail' => 'Recommendation saved for ' . $vendorName . '. It is now waiting for a different person to approve or decline.',
    ];
}

/** Approve or decline the current recommendation. A different person must sign. */
function decision_approve(int $rfqId, array $input, ?int $userId = null): array
{
    $decision = decision_get($rfqId);
    if (!$decision) {
        return ['ok' => false, 'detail' => 'Save a signed recommendation before approving or declining.'];
    }
    if ($decision['status'] !== 'recommended') {
        return ['ok' => false, 'detail' => 'This RFQ already has a final sign-off. Revise the recommendation to start the sign-off again.'];
    }

    $choice = (string) ($input['approval_decision'] ?? 'approved');
    if (!in_array($choice, ['approved', 'declined'], true)) {
        return ['ok' => false, 'detail' => 'Choose approve or decline.'];
    }
    $name = trim(str_replace("\xC2\xA0", ' ', (string) ($input['approver_name'] ?? '')));
    $title = trim((string) ($input['approver_title'] ?? ''));
    $note = mb_substr(trim((string) ($input['approval_note'] ?? '')), 0, 4000);
    $signature = trim(str_replace("\xC2\xA0", ' ', (string) ($input['approval_signature'] ?? '')));

    if (mb_strlen($name) < 2) {
        return ['ok' => false, 'detail' => 'Enter the approver\'s full name.'];
    }
    if ($title === '') {
        return ['ok' => false, 'detail' => 'Enter the approver\'s job title.'];
    }
    if (decision_norm_name($name) === decision_norm_name((string) $decision['recommended_by_name'])) {
        return ['ok' => false, 'detail' => 'The approver must be a different person from the recommender.'];
    }
    if (!decision_signature_ok($signature, $name)) {
        return ['ok' => false, 'detail' => 'The typed signature must match the approver\'s name exactly.'];
    }

    $now = date('Y-m-d H:i:s');
    getDB()->prepare(
        'UPDATE rfq_decisions
            SET status = ?, approver_name = ?, approver_title = ?, approver_user_id = ?,
                approved_at = ?, approval_decision = ?, approval_note = ?, approval_signature = ?, updated_at = ?
          WHERE rfq_id = ?'
    )->execute([
        $choice, $name, $title, $userId, $now, $choice, $note, $signature, $now, $rfqId,
    ]);

    log_rfq_activity(
        $rfqId,
        $choice === 'approved' ? 'decision_approved' : 'decision_declined',
        ($choice === 'approved' ? 'Approved' : 'Declined') . ' recommendation of '
            . (string) $decision['recommended_vendor_name'] . ' — ' . $name . ' (' . $title . ')'
            . ($note !== '' ? ': ' . mb_substr($note, 0, 300) : ''),
        $userId
    );

    return [
        'ok' => true,
        'detail' => $choice === 'approved'
            ? 'Sign-off approved. This is a decision record only — no purchase order has been issued.'
            : 'Recommendation declined. Revise the recommendation to start again.',
    ];
}
