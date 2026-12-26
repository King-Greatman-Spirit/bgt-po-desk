<?php
declare(strict_types=1);

/**
 * Excel export of the price analysis sheet. Uses the small pure-PHP xlsx
 * writer (inline strings only — supplier text can never become a formula).
 */

function analysis_export_sheets(int $rfqId): array
{
    $analysis = rfq_analysis($rfqId);
    if (empty($analysis['rfq'])) {
        return [];
    }
    $rfq = $analysis['rfq'];
    $vendors = array_values($analysis['vendors']);
    $summary = $analysis['summary'];
    $decision = $analysis['decision'];
    $weights = $analysis['weights'];
    $weightTotal = max(1, (int) $analysis['weight_total']);

    $company = trim((string) setting('analysis_company_name', '')) ?: 'BGT Oilfield Services Limited';
    $footerNote = trim((string) setting('analysis_footer_note', ''));

    /* ---- Summary ---- */
    $rows = [
        ['RFQ Response & Price Analysis'],
        ['Company', $company],
        ['RFQ', '#' . (int) $rfq['id'] . ' · ' . $rfq['title']],
        ['Category', $rfq['category'] ?: '—'],
        ['Quotes due', $rfq['due_date'] ?: '—'],
        ['Generated', date('Y-m-d H:i', strtotime((string) $analysis['generated_at']))],
        [],
        ['Response summary'],
        ['Invited vendors', (int) $summary['total']],
        ['Invitations sent', (int) $summary['sent']],
        ['Replied', (int) $summary['replied']],
        ['Awaiting reply', (int) $summary['awaiting_reply']],
        ['Quotes captured', (int) $summary['quoted']],
        ['Quotes confirmed', (int) $summary['confirmed']],
        ['Draft quotes needing review', (int) $summary['drafts']],
        ['Response rate (%)', (int) $summary['response_rate']],
        [],
        ['Scoring weights (normalised)'],
    ];
    $weightLabels = ['price' => 'Price', 'delivery' => 'Delivery', 'response' => 'Response speed',
        'payment' => 'Payment terms', 'financial' => 'Financial capacity (manual rating)'];
    foreach ($weightLabels as $key => $label) {
        $w = (int) ($weights[$key] ?? 0);
        $rows[] = [$label, $w, round($w / $weightTotal * 100, 1) . '%'];
    }
    $rows[] = [];
    $rows[] = ['Recommendation / sign-off'];
    if ($decision) {
        $rows[] = ['Status', decision_status_label((string) $decision['status'])];
        $rows[] = ['Recommended vendor', (string) $decision['recommended_vendor_name']];
        $rows[] = ['Recommended total', $decision['recommended_total'] !== null
            ? (float) $decision['recommended_total'] : null,
            (string) ($decision['recommended_currency'] ?? '')];
        $rows[] = ['Recommended by', $decision['recommended_by_name'] . ' · ' . $decision['recommended_by_title']];
        $rows[] = ['Recommendation signed', (string) $decision['recommended_at']];
        $rows[] = ['Recommendation signature', (string) $decision['recommendation_signature']];
        $rows[] = ['Recommendation note', (string) ($decision['recommendation_note'] ?? '')];
        if (!empty($decision['approval_decision'])) {
            $rows[] = ['Approver', $decision['approver_name'] . ' · ' . $decision['approver_title']];
            $rows[] = ['Decision', strtoupper((string) $decision['approval_decision'])];
            $rows[] = ['Approval signed', (string) $decision['approved_at']];
            $rows[] = ['Approval signature', (string) $decision['approval_signature']];
            $rows[] = ['Approval note', (string) ($decision['approval_note'] ?? '')];
        }
    } else {
        $rows[] = ['Status', 'Not started'];
    }
    $rows[] = [];
    $warnings = [];
    if (!empty($summary['mixed_currency'])) {
        $warnings[] = 'Mixed currencies (' . implode(', ', $summary['currencies'])
            . '): totals are not directly comparable across currencies. Price is scored only within each currency.';
    }
    if ((int) $summary['drafts'] > 0) {
        $warnings[] = (int) $summary['drafts'] . ' draft quote(s) are still awaiting confirmation and are shown provisionally.';
    }
    if ($warnings) {
        $rows[] = ['Warnings'];
        foreach ($warnings as $warning) {
            $rows[] = [$warning];
        }
        $rows[] = [];
    }
    if ($footerNote !== '') {
        $rows[] = ['Note', $footerNote];
        $rows[] = [];
    }

    $rows[] = ['Vendor comparison'];
    $rows[] = [
        'Vendor', 'Code', 'Invitation status', 'Replied?', 'Latest reply received',
        'Quote status', 'Quote ref', 'Currency', 'Subtotal', 'Tax', 'Total',
        'Delivery (days)', 'Payment (days)', 'Validity (days)', 'Financial rating (1-5)',
        'Price score', 'Delivery score', 'Response score', 'Payment score', 'Financial score',
        'Weighted score', 'Rank', 'Flags',
    ];
    foreach ($vendors as $v) {
        $rows[] = [
            (string) $v['vendor_name'],
            (string) $v['vendor_code'],
            quote_delivery_status_label((string) $v['delivery_status']),
            $v['replied'] ? 'Yes' : 'No',
            $v['latest_reply'] ? (string) $v['latest_reply']['received_at'] : '',
            $v['has_quote'] ? quote_status_label((string) $v['quote_status']) : 'No quote',
            (string) $v['quote_ref'],
            (string) $v['currency'],
            $v['subtotal'],
            $v['tax_amount'],
            $v['total'],
            $v['delivery_days'],
            $v['payment_days'],
            $v['validity_days'],
            $v['financial_rating'],
            $v['scores']['price'],
            $v['scores']['delivery'],
            $v['scores']['response'],
            $v['scores']['payment'],
            $v['scores']['financial'],
            $v['weighted'],
            $v['rank'],
            implode('; ', $v['flags']),
        ];
    }
    $sheets['Summary'] = $rows;

    /* ---- Item comparison ---- */
    $matrix = $analysis['item_matrix'];
    $itemRows = [['Item / measure']];
    foreach ($vendors as $v) {
        $itemRows[0][] = (string) $v['vendor_name'];
    }
    foreach ($matrix['items'] as $key => $item) {
        $line = [(string) $item['label']];
        foreach ($vendors as $v) {
            $cells = $matrix['cells'][(int) $v['vendor_id']][$key] ?? [];
            $parts = [];
            foreach ($cells as $cell) {
                $parts[] = quote_format_number((float) $cell['qty']) . ' ' . (string) $cell['unit']
                    . ' @ ' . quote_format_money((float) $cell['unit_price'])
                    . ' = ' . quote_format_money((float) $cell['amount']);
            }
            $line[] = implode('; ', $parts);
        }
        $itemRows[] = $line;
    }
    $measures = [
        ['Subtotal', 'subtotal', 'money'], ['Tax', 'tax_amount', 'money'], ['Total', 'total', 'money'],
        ['Delivery (days)', 'delivery_days', 'int'], ['Delivery note', 'delivery_text', 'text'],
        ['Payment (days)', 'payment_days', 'int'], ['Payment terms', 'payment_terms', 'text'],
        ['Validity (days)', 'validity_days', 'int'], ['Validity note', 'validity_text', 'text'],
        ['Quote status', 'quote_status', 'label'], ['Quote reference', 'quote_ref', 'text'],
        ['Response time (hours)', 'response_hours', 'float'], ['Financial rating (1-5)', 'financial_rating', 'int'],
        ['Financial notes', 'financial_notes', 'text'], ['Notes', 'notes', 'text'],
    ];
    foreach ($measures as [$label, $field, $type]) {
        $line = [$label];
        foreach ($vendors as $v) {
            $value = $v[$field] ?? null;
            if ($type === 'label') {
                $value = $value ? quote_status_label((string) $value) : 'No quote';
            } elseif ($type === 'text' && $value === null) {
                $value = '';
            }
            $line[] = $value;
        }
        $itemRows[] = $line;
    }
    foreach (['price' => 'Price score', 'delivery' => 'Delivery score', 'response' => 'Response score',
        'payment' => 'Payment score', 'financial' => 'Financial score'] as $key => $label) {
        $line = [$label];
        foreach ($vendors as $v) {
            $line[] = $v['has_quote'] ? $v['scores'][$key] : null;
        }
        $itemRows[] = $line;
    }
    $line = ['Weighted score'];
    foreach ($vendors as $v) {
        $line[] = $v['has_quote'] ? $v['weighted'] : null;
    }
    $itemRows[] = $line;
    $line = ['Rank'];
    foreach ($vendors as $v) {
        $line[] = $v['rank'];
    }
    $itemRows[] = $line;
    $line = ['Flags'];
    foreach ($vendors as $v) {
        $line[] = implode('; ', $v['flags']);
    }
    $itemRows[] = $line;
    $sheets['Item Comparison'] = $itemRows;

    /* ---- Line items ---- */
    $itemSheet = [['Vendor', 'Vendor code', 'Quote status', 'Currency', 'Line', 'Description', 'Qty', 'Unit', 'Unit price', 'Amount']];
    foreach ($vendors as $v) {
        foreach ($v['items'] as $i => $item) {
            $itemSheet[] = [
                (string) $v['vendor_name'],
                (string) $v['vendor_code'],
                $v['has_quote'] ? quote_status_label((string) $v['quote_status']) : 'No quote',
                (string) $v['currency'],
                $i + 1,
                (string) $item['description'],
                (float) $item['qty'],
                (string) ($item['unit'] ?? ''),
                (float) $item['unit_price'],
                (float) $item['amount'],
            ];
        }
    }
    $sheets['Line Items'] = $itemSheet;

    /* ---- Replies ---- */
    $replySheet = [['Received', 'Vendor', 'From email', 'From name', 'Subject', 'Source', 'Matched by',
        'Attachments', 'Message-ID']];
    foreach ($vendors as $v) {
        foreach ($v['replies'] as $reply) {
            $replySheet[] = [
                (string) $reply['received_at'],
                (string) $v['vendor_name'],
                (string) ($reply['from_email'] ?? ''),
                (string) ($reply['from_name'] ?? ''),
                (string) ($reply['subject'] ?? ''),
                reply_source_label((string) ($reply['source'] ?? '')),
                (string) ($reply['matched_by'] ?? ''),
                (int) ($reply['attachment_count'] ?? 0),
                '<' . (string) ($reply['message_id'] ?? '') . '>',
            ];
        }
    }
    $sheets['Replies'] = $replySheet;

    /* ---- Activity log ---- */
    $logSheet = [['When', 'User', 'Action', 'Detail']];
    foreach ($analysis['activity'] as $entry) {
        $logSheet[] = [
            (string) $entry['created_at'],
            (string) ($entry['user_name'] ?? 'System'),
            (string) $entry['action'],
            (string) ($entry['detail'] ?? ''),
        ];
    }
    $sheets['Activity Log'] = $logSheet;

    return $sheets;
}

function quote_delivery_status_label(string $status): string
{
    return match ($status) {
        'sent'    => 'Sent',
        'pending' => 'Waiting to send',
        'failed'  => 'Failed',
        default   => ucfirst($status),
    };
}

function analysis_export_write(int $rfqId, string $path): bool
{
    $sheets = analysis_export_sheets($rfqId);
    return $sheets !== [] && xlsx_write($path, $sheets);
}

function analysis_export_filename(int $rfqId): string
{
    $stmt = getDB()->prepare('SELECT title FROM rfqs WHERE id = ?');
    $stmt->execute([$rfqId]);
    $title = (string) ($stmt->fetchColumn() ?: ('rfq-' . $rfqId));
    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $title) ?? '', '-'));
    if ($slug === '') {
        $slug = 'rfq';
    }
    return 'price-analysis-rfq-' . $rfqId . '-' . substr($slug, 0, 40) . '.xlsx';
}
