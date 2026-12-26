<?php
declare(strict_types=1);

/**
 * Quote records: draft extraction from replies, human editing, confirm/reopen.
 * A quote is confirmed only by a person; nothing here awards or sends a PO.
 */

function quote_find(int $id): ?array
{
    $stmt = getDB()->prepare(
        'SELECT q.*, v.name AS vendor_name, v.code AS vendor_code, r.title AS rfq_title
           FROM rfq_quotes q
           JOIN vendors v ON v.id = q.vendor_id
           JOIN rfqs r ON r.id = q.rfq_id
          WHERE q.id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function quote_find_for_vendor(int $rfqId, int $vendorId): ?array
{
    $stmt = getDB()->prepare('SELECT * FROM rfq_quotes WHERE rfq_id = ? AND vendor_id = ? LIMIT 1');
    $stmt->execute([$rfqId, $vendorId]);
    return $stmt->fetch() ?: null;
}

function quote_items(int $quoteId): array
{
    $stmt = getDB()->prepare(
        'SELECT * FROM rfq_quote_items WHERE quote_id = ? ORDER BY position, id'
    );
    $stmt->execute([$quoteId]);
    return $stmt->fetchAll();
}

function quote_status_label(?string $status): string
{
    return match ((string) $status) {
        'confirmed' => 'Confirmed',
        'draft'     => 'Draft — needs review',
        default     => 'No quote',
    };
}

function quote_source_label(string $source): string
{
    return match ($source) {
        'reply'  => 'Read from reply',
        'manual' => 'Entered manually',
        'demo'   => 'Demo data',
        default  => ucfirst($source),
    };
}

function quote_placeholder_item(float $total, string $note = 'As quoted (lump sum)'): array
{
    return [
        'description' => $note,
        'qty'         => 1.0,
        'unit'        => 'lot',
        'unit_price'  => round($total, 2),
        'amount'      => round($total, 2),
    ];
}

/** Text the extractor reads for a reply: the message plus any readable attachments. */
function quote_reply_text(int $replyId): string
{
    $reply = reply_find($replyId);
    if (!$reply) {
        return '';
    }
    $parts = [];
    $body = trim((string) ($reply['body_text'] ?? ''));
    if ($body !== '') {
        $parts[] = $body;
    }
    foreach (reply_attachments($replyId) as $attachment) {
        $text = trim((string) ($attachment['extracted_text'] ?? ''));
        if ($text !== '') {
            $parts[] = $text;
        }
    }
    return implode("\n\n", $parts);
}

function quote_apply_items(int $quoteId, array $items): void
{
    $pdo = getDB();
    $pdo->prepare('DELETE FROM rfq_quote_items WHERE quote_id = ?')->execute([$quoteId]);
    $insert = $pdo->prepare(
        'INSERT INTO rfq_quote_items (quote_id, position, description, qty, unit, unit_price, amount)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    foreach (array_values($items) as $i => $item) {
        $insert->execute([
            $quoteId,
            $i,
            (string) $item['description'],
            (float) ($item['qty'] ?? 1),
            (string) ($item['unit'] ?? ''),
            (float) ($item['unit_price'] ?? 0),
            (float) ($item['amount'] ?? 0),
        ]);
    }
}

/**
 * Draft (or refresh) a quote from a matched reply. Confirmed quotes are
 * never overwritten: later replies stay as history. Returns quote_id or null.
 */
function quote_ingest_reply(int $replyId, ?int $userId = null): array
{
    $pdo = getDB();
    $reply = reply_find($replyId);
    if (!$reply || empty($reply['rfq_id']) || empty($reply['vendor_id'])) {
        return ['ok' => false, 'quote_id' => null, 'detail' => 'Reply is not matched to an RFQ vendor yet.'];
    }
    $rfqId = (int) $reply['rfq_id'];
    $vendorId = (int) $reply['vendor_id'];
    $existing = quote_find_for_vendor($rfqId, $vendorId);

    if ($existing && $existing['status'] === 'confirmed') {
        return [
            'ok' => true,
            'quote_id' => (int) $existing['id'],
            'kept' => true,
            'detail' => 'Quote already confirmed; newer reply kept as history.',
        ];
    }

    $text = quote_reply_text($replyId);
    $parsed = quote_parse_text($text, (string) ($reply['received_at'] ?? ''));
    $hasFigures = !empty($parsed['items']) || ($parsed['total'] !== null && $parsed['total'] > 0);
    if (!$hasFigures) {
        return [
            'ok' => true,
            'quote_id' => $existing ? (int) $existing['id'] : null,
            'skipped' => true,
            'detail' => 'Reply saved, but no quote figures were found. Add the quote manually when ready.',
        ];
    }

    $items = $parsed['items'];
    $total = $parsed['total'];
    $subtotal = $parsed['subtotal'];
    $taxAmount = $parsed['tax_amount'] ?? 0.0;
    $currency = strtoupper((string) $parsed['currency']);
    if ($currency === '') {
        $currency = strtoupper($existing['currency'] ?? '') ?: strtoupper((string) setting('analysis_default_currency', 'NGN'));
    }
    if (!$items && $total !== null && $total > 0) {
        $items = [quote_placeholder_item((float) $total, 'As quoted (lump sum — see reply)')];
        if ($subtotal === null) {
            $subtotal = $taxAmount > 0 && $total >= $taxAmount ? round($total - $taxAmount, 2) : $total;
        }
    }
    if ($total === null && $subtotal !== null) {
        $total = round($subtotal + (float) $taxAmount, 2);
    }

    $notes = implode("\n", $parsed['notes']);
    $fields = [
        'currency'              => $currency,
        'quote_ref'             => $parsed['quote_ref'] !== '' ? $parsed['quote_ref'] : (string) ($existing['quote_ref'] ?? ''),
        'subtotal'              => $subtotal,
        'tax_amount'            => $taxAmount,
        'tax_rate'              => $parsed['tax_rate'],
        'total'                 => $total,
        'delivery_days'         => $parsed['delivery_days'],
        'delivery_text'         => $parsed['delivery_text'],
        'payment_days'          => $parsed['payment_days'],
        'payment_terms'         => $parsed['payment_terms'],
        'validity_days'         => $parsed['validity_days'],
        'validity_text'         => $parsed['validity_text'],
        'extraction_confidence' => (int) $parsed['confidence'],
        'extraction_notes'      => $notes,
        'reply_id'              => $replyId,
    ];

    $pdo->beginTransaction();
    try {
        if ($existing) {
            $quoteId = (int) $existing['id'];
            $keepSource = in_array((string) $existing['source'], ['reply', 'demo'], true) ? (string) $existing['source'] : 'reply';
            $pdo->prepare(
                'UPDATE rfq_quotes
                    SET reply_id = ?, status = ?, currency = ?, quote_ref = ?, subtotal = ?, tax_amount = ?,
                        tax_rate = ?, total = ?, delivery_days = ?, delivery_text = ?, payment_days = ?,
                        payment_terms = ?, validity_days = ?, validity_text = ?, source = ?,
                        extraction_confidence = ?, extraction_notes = ?, confirmed_by = NULL, confirmed_at = NULL,
                        updated_at = ?
                  WHERE id = ?'
            )->execute([
                $replyId, 'draft', $fields['currency'], $fields['quote_ref'], $fields['subtotal'], $fields['tax_amount'],
                $fields['tax_rate'], $fields['total'], $fields['delivery_days'], $fields['delivery_text'], $fields['payment_days'],
                $fields['payment_terms'], $fields['validity_days'], $fields['validity_text'], $keepSource,
                $fields['extraction_confidence'], $fields['extraction_notes'], date('Y-m-d H:i:s'), $quoteId,
            ]);
        } else {
            $pdo->prepare(
                'INSERT INTO rfq_quotes
                    (rfq_id, vendor_id, reply_id, status, currency, quote_ref, subtotal, tax_amount, tax_rate, total,
                     delivery_days, delivery_text, payment_days, payment_terms, validity_days, validity_text,
                     source, extraction_confidence, extraction_notes, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $rfqId, $vendorId, $replyId, 'draft', $fields['currency'], $fields['quote_ref'], $fields['subtotal'],
                $fields['tax_amount'], $fields['tax_rate'], $fields['total'], $fields['delivery_days'],
                $fields['delivery_text'], $fields['payment_days'], $fields['payment_terms'], $fields['validity_days'],
                $fields['validity_text'], 'reply', $fields['extraction_confidence'], $fields['extraction_notes'],
                date('Y-m-d H:i:s'),
            ]);
            $quoteId = (int) $pdo->lastInsertId();
        }
        quote_apply_items($quoteId, $items);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    log_rfq_activity(
        $rfqId,
        $existing ? 'quote_redrafted' : 'quote_drafted',
        ($existing ? 'Draft quote refreshed' : 'Draft quote created') . ' from reply: '
            . $reply['subject'] . ($total !== null ? ' · ' . $currency . ' ' . number_format((float) $total, 2) : ''),
        $userId
    );

    return [
        'ok' => true,
        'quote_id' => $quoteId,
        'confidence' => (int) $parsed['confidence'],
        'detail' => 'Draft quote prepared from the reply — review and confirm it.',
    ];
}

/**
 * Save the editable quote form for one vendor on an RFQ.
 * Email/quote forms come in as $input; $input['items_text'] is the line-item editor.
 * Pass $confirm = true to confirm; confirmation needs a currency, a positive
 * total and at least one line item (a lump-sum item is added if none were typed).
 */
function quote_save(int $rfqId, int $vendorId, array $input, ?int $userId = null, bool $confirm = false): array
{
    $pdo = getDB();
    $stmt = $pdo->prepare(
        'SELECT rv.id AS rv_id, r.title AS rfq_title, v.name AS vendor_name
           FROM rfq_vendors rv
           JOIN rfqs r ON r.id = rv.rfq_id
           JOIN vendors v ON v.id = rv.vendor_id
          WHERE rv.rfq_id = ? AND rv.vendor_id = ?'
    );
    $stmt->execute([$rfqId, $vendorId]);
    $vendor = $stmt->fetch();
    if (!$vendor) {
        return ['ok' => false, 'detail' => 'That vendor is not invited on this RFQ.'];
    }
    $vendorName = (string) $vendor['vendor_name'];
    $existing = quote_find_for_vendor($rfqId, $vendorId);

    $defaultCurrency = strtoupper(trim((string) setting('analysis_default_currency', 'NGN')));
    $currency = strtoupper(trim((string) ($input['currency'] ?? ($existing['currency'] ?? $defaultCurrency))));
    if ($currency === '') {
        $currency = $defaultCurrency;
    }
    if (!preg_match('/^[A-Z]{3}$/', $currency)) {
        return ['ok' => false, 'detail' => 'Currency must be a 3-letter code such as NGN or USD.'];
    }

    $items = array_key_exists('items_text', $input)
        ? quote_items_from_editor_text((string) $input['items_text'])
        : ($existing ? array_map(static fn(array $it): array => [
            'description' => (string) $it['description'],
            'qty'         => (float) $it['qty'],
            'unit'        => (string) ($it['unit'] ?? ''),
            'unit_price'  => (float) $it['unit_price'],
            'amount'      => (float) $it['amount'],
        ], quote_items((int) $existing['id'])) : []);

    $itemsSum = 0.0;
    foreach ($items as $item) {
        $itemsSum += (float) $item['amount'];
    }
    $itemsSum = round($itemsSum, 2);

    /* Partial updates (for example saving only the manual financial rating)
       keep the existing figures instead of blanking them. */
    $existingValue = static function (string $key) use ($existing) {
        if (!$existing || !array_key_exists($key, $existing) || $existing[$key] === null || $existing[$key] === '') {
            return null;
        }
        return $existing[$key];
    };
    $existingMoney = static function (string $key) use ($existingValue): ?float {
        $value = $existingValue($key);
        return $value === null ? null : (float) $value;
    };
    $money = static function (string $key) use ($input, $existingMoney): ?float {
        return array_key_exists($key, $input) ? quote_input_money($input, $key) : $existingMoney($key);
    };
    $itemsEdited = array_key_exists('items_text', $input);
    $subtotal = $itemsEdited && !array_key_exists('subtotal', $input) ? null : $money('subtotal');
    $taxRate = $money('tax_rate');
    $taxAmount = $itemsEdited && !array_key_exists('tax_amount', $input) ? null : $money('tax_amount');
    $total = $itemsEdited && !array_key_exists('total', $input) ? null : $money('total');

    if ($subtotal === null && $items) {
        $subtotal = $itemsSum;
    }
    if ($taxAmount === null) {
        $taxAmount = ($taxRate !== null && $subtotal !== null) ? round($subtotal * $taxRate / 100, 2) : 0.0;
    }
    if ($taxRate === null && $taxAmount > 0 && $subtotal !== null && $subtotal > 0) {
        $taxRate = round($taxAmount / $subtotal * 100, 2);
    }
    if ($total === null && $subtotal !== null) {
        $total = round($subtotal + $taxAmount, 2);
    }
    if (!$items && $total !== null && $total > 0) {
        $items = [quote_placeholder_item($total)];
        if ($subtotal === null) {
            $subtotal = $taxAmount > 0 && $total >= $taxAmount ? round($total - $taxAmount, 2) : $total;
        }
    }

    if ($confirm) {
        if ($total === null || $total <= 0) {
            return ['ok' => false, 'detail' => 'A quote needs a positive total before it can be confirmed.'];
        }
        if (!$items) {
            return ['ok' => false, 'detail' => 'Add at least one line item before confirming the quote.'];
        }
    }

    $intField = static function (string $key) use ($input, $existingValue): ?int {
        if (array_key_exists($key, $input)) {
            return quote_input_int($input, $key, 0, 3650);
        }
        $value = $existingValue($key);
        return $value === null ? null : (int) $value;
    };
    $deliveryDays = $intField('delivery_days');
    $paymentDays = $intField('payment_days');
    $validityDays = $intField('validity_days');
    if (array_key_exists('financial_rating', $input)) {
        $ratingRaw = trim((string) $input['financial_rating']);
        $financialRating = $ratingRaw === '' ? null : quote_input_int($input, 'financial_rating', 1, 5);
    } else {
        $ratingExisting = $existingValue('financial_rating');
        $financialRating = $ratingExisting === null ? null : (int) $ratingExisting;
    }

    $quoteRef = mb_substr(trim((string) ($input['quote_ref'] ?? ($existing['quote_ref'] ?? ''))), 0, 100);
    $deliveryText = mb_substr(trim((string) ($input['delivery_text'] ?? ($existing['delivery_text'] ?? ''))), 0, 255);
    $paymentTerms = mb_substr(trim((string) ($input['payment_terms'] ?? ($existing['payment_terms'] ?? ''))), 0, 255);
    $validityText = mb_substr(trim((string) ($input['validity_text'] ?? ($existing['validity_text'] ?? ''))), 0, 255);
    $financialNotes = mb_substr(trim((string) ($input['financial_notes'] ?? ($existing['financial_notes'] ?? ''))), 0, 2000);
    $notes = mb_substr(trim((string) ($input['notes'] ?? ($existing['notes'] ?? ''))), 0, 4000);

    $source = $existing ? (string) $existing['source'] : (string) ($input['source'] ?? 'manual');
    if (!in_array($source, ['reply', 'manual', 'demo'], true)) {
        $source = 'manual';
    }
    $confidence = $existing
        ? (int) $existing['extraction_confidence']
        : (int) ($input['extraction_confidence'] ?? 100);
    $extractionNotes = $existing
        ? (string) ($existing['extraction_notes'] ?? '')
        : (string) ($input['extraction_notes'] ?? 'Entered manually');
    $replyId = $existing && !empty($existing['reply_id']) ? (int) $existing['reply_id'] : null;

    $now = date('Y-m-d H:i:s');
    $status = $confirm ? 'confirmed' : 'draft';
    $confirmedBy = $confirm ? $userId : null;
    $confirmedAt = $confirm ? $now : null;

    $pdo->beginTransaction();
    try {
        if ($existing) {
            $quoteId = (int) $existing['id'];
            $pdo->prepare(
                'UPDATE rfq_quotes
                    SET status = ?, currency = ?, quote_ref = ?, subtotal = ?, tax_amount = ?, tax_rate = ?, total = ?,
                        delivery_days = ?, delivery_text = ?, payment_days = ?, payment_terms = ?,
                        validity_days = ?, validity_text = ?, financial_rating = ?, financial_notes = ?, notes = ?,
                        source = ?, extraction_confidence = ?, extraction_notes = ?, confirmed_by = ?, confirmed_at = ?,
                        updated_at = ?
                  WHERE id = ?'
            )->execute([
                $status, $currency, $quoteRef, $subtotal, $taxAmount, $taxRate, $total,
                $deliveryDays, $deliveryText, $paymentDays, $paymentTerms,
                $validityDays, $validityText, $financialRating, $financialNotes, $notes,
                $source, $confidence, $extractionNotes, $confirmedBy, $confirmedAt, $now, $quoteId,
            ]);
        } else {
            $pdo->prepare(
                'INSERT INTO rfq_quotes
                    (rfq_id, vendor_id, reply_id, status, currency, quote_ref, subtotal, tax_amount, tax_rate, total,
                     delivery_days, delivery_text, payment_days, payment_terms, validity_days, validity_text,
                     financial_rating, financial_notes, notes, source, extraction_confidence, extraction_notes,
                     confirmed_by, confirmed_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $rfqId, $vendorId, $replyId, $status, $currency, $quoteRef, $subtotal, $taxAmount, $taxRate, $total,
                $deliveryDays, $deliveryText, $paymentDays, $paymentTerms, $validityDays, $validityText,
                $financialRating, $financialNotes, $notes, $source, $confidence, $extractionNotes,
                $confirmedBy, $confirmedAt, $now,
            ]);
            $quoteId = (int) $pdo->lastInsertId();
        }
        quote_apply_items($quoteId, $items);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'detail' => 'Could not save the quote: ' . $e->getMessage()];
    }

    log_rfq_activity(
        $rfqId,
        $confirm ? 'quote_confirmed' : 'quote_draft_saved',
        ($confirm ? 'Confirmed' : 'Saved draft') . ' quote from ' . $vendorName
            . ($total !== null ? ' — ' . $currency . ' ' . number_format((float) $total, 2) : ''),
        $userId
    );

    return [
        'ok' => true,
        'quote_id' => $quoteId,
        'detail' => $confirm
            ? 'Quote from ' . $vendorName . ' confirmed and now included in scoring.'
            : 'Quote draft for ' . $vendorName . ' saved. Confirm it when the figures are checked.',
    ];
}

function quote_reopen(int $quoteId, ?int $userId = null): array
{
    $quote = quote_find($quoteId);
    if (!$quote) {
        return ['ok' => false, 'detail' => 'Quote not found.'];
    }
    if ($quote['status'] !== 'confirmed') {
        return ['ok' => true, 'detail' => 'Quote is already a draft.'];
    }
    getDB()->prepare(
        'UPDATE rfq_quotes SET status = ?, confirmed_by = NULL, confirmed_at = NULL, updated_at = ? WHERE id = ?'
    )->execute(['draft', date('Y-m-d H:i:s'), $quoteId]);
    log_rfq_activity(
        (int) $quote['rfq_id'],
        'quote_reopened',
        'Reopened confirmed quote from ' . $quote['vendor_name'] . ' for review',
        $userId
    );
    return ['ok' => true, 'detail' => 'Quote reopened. Confirm it again after checking any edits.'];
}

function quote_delete(int $quoteId, ?int $userId = null): array
{
    $quote = quote_find($quoteId);
    if (!$quote) {
        return ['ok' => false, 'detail' => 'Quote not found.'];
    }
    getDB()->prepare('DELETE FROM rfq_quotes WHERE id = ?')->execute([$quoteId]);
    log_rfq_activity(
        (int) $quote['rfq_id'],
        'quote_deleted',
        'Deleted quote from ' . $quote['vendor_name'],
        $userId
    );
    return ['ok' => true, 'detail' => 'Quote deleted.'];
}

/** Re-run extraction from the linked reply, discarding draft edits. */
function quote_reparse_draft(int $quoteId, ?int $userId = null): array
{
    $quote = quote_find($quoteId);
    if (!$quote) {
        return ['ok' => false, 'detail' => 'Quote not found.'];
    }
    if ($quote['status'] === 'confirmed') {
        return ['ok' => false, 'detail' => 'Reopen the quote before re-reading the reply.'];
    }
    if (empty($quote['reply_id'])) {
        return ['ok' => false, 'detail' => 'This quote is not linked to a reply.'];
    }
    $result = quote_ingest_reply((int) $quote['reply_id'], $userId);
    if (!empty($result['quote_id'])) {
        log_rfq_activity((int) $quote['rfq_id'], 'quote_reparsed', 'Re-read reply for ' . $quote['vendor_name'], $userId);
    }
    return $result;
}
