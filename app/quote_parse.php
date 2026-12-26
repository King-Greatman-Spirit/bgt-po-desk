<?php
declare(strict_types=1);

/**
 * Reading a supplier's quotation text.
 *
 * Suppliers format quotes in every possible way, so this is a best-effort
 * extractor: it drafts numbers and line items and reports how sure it is.
 * Nothing is final until a person reviews and confirms the quote.
 */

/* ------------------------------------------------------------
 * Values
 * ---------------------------------------------------------- */

function quote_round(?float $value, int $places = 2): ?float
{
    return $value === null ? null : round($value, $places);
}

function quote_parse_money(string $value): ?float
{
    $value = str_replace("\xC2\xA0", ' ', trim($value));
    if ($value === '') {
        return null;
    }
    if (!preg_match('/-?\d[\d,\s]*(?:\.\d+)?/', $value, $m)) {
        return null;
    }
    $num = preg_replace('/\s+/', '', $m[0]) ?? $m[0];
    if (str_contains($num, ',') && str_contains($num, '.')) {
        $num = str_replace(',', '', $num);
    } elseif (preg_match('/^-?\d+,\d{1,2}$/', $num)) {
        $num = str_replace(',', '.', $num);
    } else {
        $num = str_replace(',', '', $num);
    }
    return is_numeric($num) ? (float) $num : null;
}

function quote_input_money(array $input, string $key): ?float
{
    if (!array_key_exists($key, $input)) {
        return null;
    }
    $raw = trim((string) $input[$key]);
    return $raw === '' ? null : quote_parse_money($raw);
}

function quote_input_int(array $input, string $key, ?int $min = null, ?int $max = null): ?int
{
    if (!array_key_exists($key, $input)) {
        return null;
    }
    $raw = trim((string) $input[$key]);
    if ($raw === '' || !is_numeric($raw)) {
        return null;
    }
    $value = (int) round((float) $raw);
    if ($min !== null) {
        $value = max($min, $value);
    }
    if ($max !== null) {
        $value = min($max, $value);
    }
    return $value;
}

function quote_parse_qty(string $raw): ?float
{
    if (!preg_match('/\d[\d,]*(?:\.\d+)?/', $raw, $m)) {
        return null;
    }
    $num = str_replace(',', '', $m[0]);
    return is_numeric($num) ? (float) $num : null;
}

function quote_format_number(?float $number, int $places = 2): string
{
    if ($number === null) {
        return '';
    }
    $text = number_format($number, $places, '.', '');
    return rtrim(rtrim($text, '0'), '.');
}

function quote_format_money(?float $amount, string $currency = ''): string
{
    if ($amount === null) {
        return '—';
    }
    return trim(($currency !== '' ? $currency . ' ' : '') . number_format($amount, 2));
}

function quote_money_pattern(): string
{
    return '(?:(?:NGN|USD|EUR|GBP|ZAR|KES|GHS)\s*|₦\s*|\$\s*|€\s*|£\s*)?\d[\d,]*(?:\.\d{1,4})?';
}

/** All money-looking tokens on a line, ignoring percentages like 7.5%. */
function quote_money_tokens(string $text): array
{
    if (!preg_match_all('/' . quote_money_pattern() . '/i', $text, $m, PREG_OFFSET_CAPTURE)) {
        return [];
    }
    $out = [];
    foreach ($m[0] as [$token, $offset]) {
        $after = substr($text, $offset + strlen((string) $token), 4);
        if (preg_match('/^\s*%/', (string) $after)) {
            continue;
        }
        $value = quote_parse_money((string) $token);
        if ($value !== null) {
            $out[] = ['value' => $value, 'offset' => (int) $offset, 'token' => (string) $token];
        }
    }
    return $out;
}

/** The last money amount on a line (label lines often carry a rate first). */
function quote_line_amount(string $line): ?float
{
    $tokens = quote_money_tokens($line);
    return $tokens ? (float) end($tokens)['value'] : null;
}

/** The first money amount on a line. */
function quote_line_first_amount(string $line): ?float
{
    $tokens = quote_money_tokens($line);
    return $tokens ? (float) $tokens[0]['value'] : null;
}

/* ------------------------------------------------------------
 * Dates and durations
 * ---------------------------------------------------------- */

function quote_duration_days(string $text): ?int
{
    $text = strtolower($text);

    if (preg_match(
        '/(\d+(?:\.\d+)?)\s*(?:-|–|to)\s*(\d+(?:\.\d+)?)\s*(working\s+|business\s+|calendar\s+)?(day|week|month)s?\b/i',
        $text,
        $m
    )) {
        $factor = match ($m[4]) {
            'week'  => 7,
            'month' => 30,
            default => 1,
        };
        return (int) ceil(max((float) $m[1], (float) $m[2]) * $factor);
    }

    if (preg_match('/(\d+(?:\.\d+)?)\s*(working\s+|business\s+|calendar\s+)?(day|week|month)s?\b/i', $text, $m)) {
        $factor = match ($m[3]) {
            'week'  => 7,
            'month' => 30,
            default => 1,
        };
        return (int) ceil((float) $m[1] * $factor);
    }

    if (preg_match('/\b(\d{1,3})\s*d\b/i', $text, $m)) {
        return (int) $m[1];
    }

    if (preg_match('/\b(immediate(?:ly)?|ex[-\s]?stock|from\s+stock|stock\s+available|same[-\s]day|ready\s+now|asap)\b/i', $text)) {
        return 0;
    }
    if (preg_match('/\bnext[-\s]day\b/i', $text)) {
        return 1;
    }

    return null;
}

function quote_parse_date(string $text, string $reference = ''): ?DateTimeImmutable
{
    $text = trim($text, " \t.,;()");
    if ($text === '') {
        return null;
    }
    $tz = new DateTimeZone('Africa/Lagos');

    if (preg_match('/\b(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2,4})\b/', $text, $m)) {
        $day = (int) $m[1];
        $month = (int) $m[2];
        $year = (int) $m[3];
        if ($year < 100) {
            $year += 2000;
        }
        if (checkdate($month, $day, $year)) {
            return new DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day), $tz);
        }
    }

    $base = $reference !== '' && strtotime($reference) !== false ? (int) strtotime($reference) : time();
    $candidates = [$text];
    if (preg_match('/\b(\d{1,2}(?:st|nd|rd|th)?\s+[A-Za-z]{3,9}\.?\s+\d{2,4})\b/', $text, $m)) {
        $candidates[] = $m[1];
    }
    if (preg_match('/\b([A-Za-z]{3,9}\.?\s+\d{1,2}(?:st|nd|rd|th)?,?\s+\d{2,4})\b/', $text, $m)) {
        $candidates[] = $m[1];
    }
    foreach ($candidates as $candidate) {
        $ts = strtotime($candidate, $base);
        if ($ts !== false) {
            return (new DateTimeImmutable('@' . $ts))->setTimezone($tz)->setTime(0, 0);
        }
    }
    return null;
}

/* ------------------------------------------------------------
 * Whole-quote text parser
 * ---------------------------------------------------------- */

function quote_detect_currency(string $text): string
{
    $hits = [];
    $codes = ['NGN', 'USD', 'EUR', 'GBP', 'ZAR', 'KES', 'GHS'];
    if (preg_match_all('/\b(NGN|USD|EUR|GBP|ZAR|KES|GHS)\b/i', $text, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[1] as [$code, $offset]) {
            $hits[] = ['code' => strtoupper((string) $code), 'offset' => (int) $offset];
        }
    }
    $symbols = ['₦' => 'NGN', '$' => 'USD', '€' => 'EUR', '£' => 'GBP'];
    foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $offset => $char) {
        if (isset($symbols[$char])) {
            $hits[] = ['code' => $symbols[$char], 'offset' => (int) $offset];
        }
    }
    if (!$hits) {
        return '';
    }
    usort($hits, static fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);
    $counts = [];
    $first = [];
    foreach ($hits as $hit) {
        $counts[$hit['code']] = ($counts[$hit['code']] ?? 0) + 1;
        $first[$hit['code']] ??= $hit['offset'];
    }
    $best = '';
    foreach ($counts as $code => $count) {
        if ($best === '' || $count > $counts[$best] || ($count === $counts[$best] && $first[$code] < $first[$best])) {
            $best = $code;
        }
    }
    return $best;
}

function quote_is_summary_line(string $line): bool
{
    $line = trim(preg_replace('/^[*•\-]\s+/', '', trim($line)) ?? $line);
    if (preg_match('/^(?:sub[\s\-]*total|grand\s+total|total(?:\s+(?:amount|due|incl|including|payable|price))?\b|vat\b|tax\b|discount\b|amount\s+due\b|balance\s+due\b|payment(?:\s+terms?)?\b|valid(?:ity)?\b|delivery\s*(?:time|period|lead\s*time|charge|fee|terms?)?\s*[:\-–]|lead\s*time\b|quote\s+(?:ref|no\.?|number|date)\b|notes?\b|terms?\s*(?:and|&)\s*conditions\b)/i', $line)) {
        return true;
    }
    return (bool) preg_match('/\b(?:sub[\s\-]*total|grand\s+total)\b/i', $line);
}

/**
 * Pull fields and line items out of one block of quote text.
 * Returns the draft fields plus 'confidence' (0-100) and 'notes'.
 */
function quote_parse_text(string $text, string $receivedAt = ''): array
{
    $receivedAt = $receivedAt !== '' ? $receivedAt : date('Y-m-d H:i:s');
    $reference = $receivedAt;
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = str_replace("\xC2\xA0", ' ', $text);
    $lines = explode("\n", $text);

    $quoteRef = '';
    $subtotal = null;
    $taxAmount = null;
    $taxRate = null;
    $total = null;
    $deliveryDays = null;
    $deliveryText = '';
    $paymentDays = null;
    $paymentTerms = '';
    $validityDays = null;
    $validityText = '';
    $notes = [];

    foreach ($lines as $rawLine) {
        $line = trim(preg_replace('/^[*•\-]\s+/', '', rtrim($rawLine)) ?? rtrim($rawLine));
        if ($line === '') {
            continue;
        }

        /* Quote reference */
        if ($quoteRef === '' && preg_match(
            '/\b(?:(?:quote|quotation|offer)\s*(?:ref(?:erence)?|no\.?|number|#)|ref(?:erence)?\s*(?:no\.?|#)?\s*[:#])\s*[:#\-]?\s*([A-Z0-9][A-Z0-9\/\-_.]{1,30})/i',
            $line,
            $m
        )) {
            $candidate = rtrim((string) $m[1], '.,;');
            if (!preg_match('/^(?:RFQ|PO)$/i', $candidate)) {
                $quoteRef = mb_substr($candidate, 0, 100);
            }
        }

        $lower = strtolower($line);
        $isSubtotal = (bool) preg_match('/^(?:sub[\s\-]*total|net\s+(?:amount|total|value))\b/i', $line);
        $totalLike = (bool) preg_match('/^(?:grand\s+total|total\b|amount\s+due\b|balance\s+due\b|total\s+amount\b)/i', $line)
            && !preg_match('/^total\s+(?:type|qty|quantity|items?|weight|discount|tax|vat|number|no\b)/i', $line);
        $isTax = (bool) preg_match('/^(?:vat|tax|sales\s+tax|withholding\s+tax)\b/i', $line)
            && !preg_match('/\b(?:id|number|no\.?|identification|registration|tin|inn)\b/i', $line);

        if ($isSubtotal) {
            $amount = quote_line_amount($line);
            if ($amount !== null && $subtotal === null) {
                $subtotal = $amount;
                $notes[] = 'Subtotal read from: ' . mb_substr($line, 0, 80);
            }
        } elseif ($totalLike) {
            $amount = quote_line_amount($line);
            if ($amount !== null && $total === null) {
                $total = $amount;
                $notes[] = 'Total read from: ' . mb_substr($line, 0, 80);
            }
        } elseif ($isTax) {
            if ($taxRate === null && preg_match('/(\d+(?:\.\d+)?)\s*%/', $line, $rm)) {
                $taxRate = (float) $rm[1];
            }
            $amount = quote_line_amount($line);
            if ($amount !== null && $taxAmount === null) {
                $taxAmount = $amount;
                $notes[] = 'Tax read from: ' . mb_substr($line, 0, 80);
            }
        }

        /* Delivery time */
        if ($deliveryDays === null) {
            $deliveryLine = '';
            if (preg_match('/\b(?:delivery\s*(?:time|period|lead\s*time)?|lead\s*time)\b\s*[:\-–]?\s*(.+)$/i', $line, $dm)) {
                $deliveryLine = trim($dm[0]);
            } elseif (preg_match('/\bdelivery\s+(?:within|in|of)\b\s*(.+)$/i', $line, $dm)) {
                $deliveryLine = trim($dm[0]);
            }
            if ($deliveryLine !== '' && !preg_match('/\b(?:charge|fee|cost|address|location|terms?)\b/i', strtolower($deliveryLine))) {
                $days = quote_duration_days($deliveryLine);
                if ($days !== null) {
                    $deliveryDays = $days;
                    $deliveryText = mb_substr(trim($deliveryLine), 0, 255);
                    $notes[] = 'Delivery time: ' . $days . ' day(s) from "' . mb_substr($deliveryLine, 0, 70) . '"';
                }
            }
        }

        /* Payment terms */
        if ($paymentDays === null) {
            $paymentLine = '';
            if (preg_match('/\b(?:payment\s*(?:terms?|conditions?)?|terms?\s+of\s+payment)\b\s*[:\-–]?\s*(.+)$/i', $line, $pm)) {
                $paymentLine = trim($pm[0]);
            } elseif (preg_match('/\bnet\s*(\d{1,3})\b/i', $line, $nm)) {
                $paymentLine = trim($nm[0]);
            }
            if ($paymentLine !== '') {
                $days = quote_duration_days($paymentLine);
                if ($days === null && preg_match('/\bnet\s*(\d{1,3})\b/i', $paymentLine, $nm2)) {
                    $days = (int) $nm2[1];
                }
                if ($days === null && preg_match('/\b(advance|cash|on\s+delivery|before\s+delivery)\b/i', $paymentLine)) {
                    $days = 0;
                }
                if ($days !== null) {
                    $paymentDays = $days;
                    $paymentTerms = mb_substr(trim($paymentLine), 0, 255);
                    $notes[] = 'Payment terms: ' . $days . ' day(s) from "' . mb_substr($paymentLine, 0, 70) . '"';
                }
            }
        }

        /* Validity */
        if ($validityDays === null && ($validityText === '' || $validityDays === null)) {
            if (preg_match('/\b(?:validity(?:\s+period)?|quote\s+valid(?:ity)?|offer\s+valid(?:ity)?|valid)\b\s*[:\-–]?\s*(.+)$/i', $line, $vm)) {
                $validityPart = trim($vm[1]);
                $days = null;
                if (preg_match('/\b(?:until|till|up\s+to|before)\b/i', $validityPart)) {
                    $expiry = quote_parse_date($validityPart, $reference);
                    if ($expiry !== null) {
                        $refTs = strtotime(substr($reference, 0, 10) . ' 00:00:00') ?: time();
                        $days = max(0, (int) floor(($expiry->getTimestamp() - $refTs) / 86400));
                    }
                }
                if ($days === null) {
                    $days = quote_duration_days($validityPart);
                }
                if ($days !== null) {
                    $validityDays = $days;
                    $validityText = mb_substr(trim($vm[0]), 0, 255);
                    $notes[] = 'Validity: ' . $days . ' day(s) from "' . mb_substr(trim($vm[0]), 0, 70) . '"';
                }
            }
        }
    }

    /* Line items */
    $items = quote_parse_items($text);

    $currency = quote_detect_currency($text);

    /* Fill gaps where the arithmetic is unambiguous. */
    $itemsSum = 0.0;
    foreach ($items as $item) {
        $itemsSum += (float) ($item['amount'] ?? 0);
    }
    if ($subtotal === null && $total !== null && $taxAmount !== null && $total >= $taxAmount) {
        $subtotal = $total - $taxAmount;
        $notes[] = 'Subtotal worked out as total minus tax';
    } elseif ($subtotal === null && $items && $itemsSum > 0) {
        $subtotal = round($itemsSum, 2);
        $notes[] = 'Subtotal added up from line items';
    } elseif ($subtotal === null && $total !== null) {
        $subtotal = $total;
    }
    if ($taxAmount === null && $taxRate !== null && $subtotal !== null) {
        $taxAmount = round($subtotal * $taxRate / 100, 2);
        $notes[] = 'Tax worked out from ' . quote_format_number($taxRate) . '%';
    }
    if ($taxRate === null && $taxAmount !== null && $subtotal !== null && $subtotal > 0) {
        $taxRate = round($taxAmount / $subtotal * 100, 2);
    }
    if ($total === null && $subtotal !== null) {
        $total = round($subtotal + (float) ($taxAmount ?? 0), 2);
        $notes[] = $taxAmount !== null
            ? 'Total added up from subtotal + tax'
            : 'Total taken from subtotal (no tax line found)';
    }
    if ($taxAmount === null) {
        $taxAmount = 0.0;
    }

    if ($items) {
        $notes[] = count($items) . ' line item(s) read — check quantities and prices';
    } else {
        $notes[] = 'No line items read — enter them manually';
    }
    if ($total === null) {
        $notes[] = 'No total found — fill it in';
    }
    if ($deliveryDays === null) {
        $notes[] = 'Delivery time not found';
    }
    if ($paymentDays === null) {
        $notes[] = 'Payment terms not found';
    }
    if ($validityDays === null) {
        $notes[] = 'Validity period not found';
    }

    if ($items && $total !== null && $total > 0) {
        if (abs($itemsSum - $total) > max(1.0, $total * 0.01) && abs($itemsSum - (float) $subtotal) > 1.0) {
            $notes[] = 'Check: line items add up to ' . quote_format_number(round($itemsSum, 2)) . ', which differs from the stated total';
        }
    }

    /* Confidence: how many useful fields were found. */
    $confidence = 10;
    if ($total !== null && $total > 0) {
        $confidence += 30;
    }
    if ($items) {
        $confidence += 20;
    }
    if ($currency !== '') {
        $confidence += 10;
    }
    if ($subtotal !== null) {
        $confidence += 5;
    }
    if ($deliveryDays !== null) {
        $confidence += 10;
    }
    if ($paymentDays !== null) {
        $confidence += 5;
    }
    if ($validityDays !== null) {
        $confidence += 5;
    }
    if ($quoteRef !== '') {
        $confidence += 5;
    }
    $confidence = min(100, $confidence);

    return [
        'quote_ref'    => $quoteRef,
        'currency'     => $currency,
        'subtotal'     => $subtotal,
        'tax_amount'   => $taxAmount,
        'tax_rate'     => $taxRate,
        'total'        => $total,
        'delivery_days'=> $deliveryDays,
        'delivery_text'=> $deliveryText,
        'payment_days' => $paymentDays,
        'payment_terms'=> $paymentTerms,
        'validity_days'=> $validityDays,
        'validity_text'=> $validityText,
        'items'        => $items,
        'confidence'   => $confidence,
        'notes'        => array_values(array_unique($notes)),
    ];
}

/* ------------------------------------------------------------
 * Line items
 * ---------------------------------------------------------- */

function quote_item_header_map(array $cells): ?array
{
    $map = ['desc' => null, 'qty' => null, 'unit' => null, 'unit_price' => null, 'amount' => null];
    foreach ($cells as $i => $cell) {
        $c = strtolower(trim(preg_replace('/[^a-z0-9 ]+/i', ' ', (string) $cell) ?? ''));
        $c = trim(preg_replace('/\s+/', ' ', $c) ?? '');
        if ($c === '') {
            continue;
        }
        if ($map['desc'] === null && preg_match('/\b(description|item|particulars?|products?|goods|services?|details?)\b/', $c)) {
            $map['desc'] = $i;
        } elseif ($map['qty'] === null && preg_match('/\b(qty|quantity)\b/', $c)) {
            $map['qty'] = $i;
        } elseif ($map['amount'] === null && preg_match('/\b(amount|total|extended|line total|total price)\b/', $c)) {
            $map['amount'] = $i;
        } elseif ($map['unit_price'] === null && preg_match('/\b(unit price|unit cost|rate|price)\b/', $c)) {
            $map['unit_price'] = $i;
        } elseif ($map['unit'] === null && preg_match('/^(unit|uom|unit of measure|measure)$/', $c)) {
            $map['unit'] = $i;
        }
    }
    $found = count(array_filter($map, static fn($v): bool => $v !== null));
    if ($map['desc'] !== null && ($map['qty'] !== null || $map['unit_price'] !== null || $map['amount'] !== null) && $found >= 3) {
        return $map;
    }
    return null;
}

function quote_is_separator_row(array $cells): bool
{
    $joined = trim(implode('', $cells));
    return $joined !== '' && (bool) preg_match('/^[\s\-–—=:|+]+$/', $joined);
}

function quote_clean_item_description(string $description): string
{
    $description = trim($description);
    $description = preg_replace('/^\d{1,3}[.)]\s+/', '', $description) ?? $description;
    $description = trim($description, " \t-–—:;,");
    $description = preg_replace('/\s+/', ' ', $description) ?? $description;
    return mb_substr($description, 0, 240);
}

function quote_item_from_cells(array $cells, ?array $map): ?array
{
    $cells = array_map(static fn($c): string => trim((string) $c), array_values($cells));
    $description = '';
    $qtyRaw = '';
    $unit = '';
    $priceRaw = '';
    $amountRaw = '';

    if ($map !== null) {
        $description = (string) ($cells[$map['desc']] ?? '');
        $qtyRaw = $map['qty'] !== null ? (string) ($cells[$map['qty']] ?? '') : '';
        $unit = $map['unit'] !== null ? (string) ($cells[$map['unit']] ?? '') : '';
        $priceRaw = $map['unit_price'] !== null ? (string) ($cells[$map['unit_price']] ?? '') : '';
        $amountRaw = $map['amount'] !== null ? (string) ($cells[$map['amount']] ?? '') : '';
    } else {
        $n = count($cells);
        /* Drop empty trailing cells. */
        while ($n > 0 && $cells[$n - 1] === '') {
            $n--;
        }
        $cells = array_slice($cells, 0, $n);
        if ($n < 3) {
            return null;
        }
        /* A leading line number next to a description cell. */
        if ($n >= 4 && preg_match('/^\d{1,3}[.)]?$/', $cells[0]) && preg_match('/[A-Za-z]/', $cells[1])) {
            array_shift($cells);
            $n--;
        }
        $qtyRaw = '';
        $priceRaw = (string) $cells[$n - 2];
        $amountRaw = (string) $cells[$n - 1];

        /* Look for qty in the cells to the left of the price. */
        $idx = $n - 3;
        $qtyCell = $cells[$idx] ?? '';
        $qty = quote_parse_qty($qtyCell);
        if ($qty !== null && !preg_match('/\d[\d,]*\.\d{2}/', $qtyCell)) {
            $qtyRaw = $qtyCell;
            $idx--;
            if ($idx >= 1 && preg_match('/^[A-Za-z.\/]{1,10}$/', $cells[$idx])) {
                $unit = $cells[$idx];
                $idx--;
            }
        } elseif (quote_parse_money($priceRaw) !== null && quote_parse_money($amountRaw) !== null && $qty === null) {
            /* description | unit price | amount */
            $qtyRaw = '1';
            $priceRaw = (string) $cells[$n - 2];
            $amountRaw = (string) $cells[$n - 1];
            $idx = $n - 3;
        }
        $description = implode(' ', array_slice($cells, 0, max(1, $idx + 1)));
    }

    $description = quote_clean_item_description($description);
    if ($description === '' || !preg_match('/[A-Za-z]/', $description)) {
        return null;
    }
    if (quote_is_summary_line($description)) {
        return null;
    }
    $qty = quote_parse_qty($qtyRaw);
    $qty = $qty !== null && $qty > 0 ? $qty : 1.0;
    if ($unit === '' && preg_match('/\d[\d,]*(?:\.\d+)?\s*([A-Za-z]{1,8})\b/', $qtyRaw, $um)) {
        $unit = $um[1];
    }
    $unit = preg_replace('/[^A-Za-z0-9.\/ -]+/', '', trim($unit)) ?? '';
    $unit = mb_substr(trim($unit), 0, 30);

    $unitPrice = quote_parse_money($priceRaw);
    $amount = quote_parse_money($amountRaw);

    if ($unitPrice === null && $amount !== null) {
        $unitPrice = $qty > 0 ? $amount / $qty : null;
    }
    if ($amount === null && $unitPrice !== null) {
        $amount = $qty * $unitPrice;
    }
    if ($unitPrice === null || $amount === null) {
        return null;
    }

    return [
        'description' => $description,
        'qty'         => $qty,
        'unit'        => $unit,
        'unit_price'  => round((float) $unitPrice, 2),
        'amount'      => round((float) $amount, 2),
    ];
}

function quote_item_from_plain_line(string $line): ?array
{
    $line = trim(str_replace("\t", '  ', $line));
    if ($line === '' || strlen($line) > 300) {
        return null;
    }
    if (preg_match('/^\s*(?:page|tel|phone|email|e-mail|www\.|http|bank|account|sort\s+code|rc\s+number|signature)/i', $line)) {
        return null;
    }
    if (quote_is_summary_line($line)) {
        return null;
    }

    /* Reject lines that look like the letter's prose rather than a table row. */
    $work = preg_replace('/^\s*(?:\d{1,3}[.)]|[-*•])\s+/', '', $line) ?? $line;

    $money = '\d[\d,]*(?:\.\d{1,2})?';
    $cur = '(?:(?:NGN|USD|EUR|GBP|ZAR|KES|GHS)\s*|₦\s*|\$\s*|€\s*|£\s*)?';
    $units = '(?:pcs|pc|ea|each|units?|nos?|no\.?|sets?|lots?|box(?:es)?|m|mtrs?|meters?|kg|ltrs?|litres?|rolls?|pairs?|sheets?|lengths?)';

    /* "Description  qty unit @ unit-price = amount" (also at/x/×) */
    if (preg_match(
        '/^(.{2,160}?)[\s,;]+(\d{1,5}(?:\.\d+)?)\s*(' . $units . ')?\s*(?:@|at|x|×)\s*' . $cur . '(' . $money . ')\s*(?:=|→|–|—|-|:)?\s*' . $cur . '(' . $money . ')?\s*$/i',
        $work,
        $m
    )) {
        $description = quote_clean_item_description($m[1]);
        if ($description === '' || quote_is_summary_line($description)) {
            return null;
        }
        $qty = (float) $m[2];
        $unitPrice = quote_parse_money($m[4]);
        $amount = isset($m[5]) && $m[5] !== '' ? quote_parse_money($m[5]) : null;
        if ($unitPrice === null) {
            return null;
        }
        if ($amount === null) {
            $amount = $qty * $unitPrice;
        }
        return [
            'description' => $description,
            'qty'         => $qty,
            'unit'        => trim((string) ($m[3] ?? '')),
            'unit_price'  => round($unitPrice, 2),
            'amount'      => round($amount, 2),
        ];
    }

    /* Whitespace columns: "Description     qty  [unit]  unit-price  amount" */
    if (preg_match(
        '/^(.{2,160}?)\s{2,}(\d{1,5}(?:\.\d+)?)\s+(' . $units . ')?\s*' . $cur . '(' . $money . ')\s+' . $cur . '(' . $money . ')\s*$/i',
        $work,
        $m
    )) {
        $description = quote_clean_item_description($m[1]);
        if ($description === '' || quote_is_summary_line($description) || !preg_match('/[A-Za-z]/', $description)) {
            return null;
        }
        $qty = (float) $m[2];
        $unitPrice = quote_parse_money($m[4]);
        $amount = quote_parse_money($m[5]);
        if ($unitPrice === null || $amount === null) {
            return null;
        }
        return [
            'description' => $description,
            'qty'         => $qty,
            'unit'        => trim((string) ($m[3] ?? '')),
            'unit_price'  => round($unitPrice, 2),
            'amount'      => round($amount, 2),
        ];
    }

    /* Tight columns with decimal amounts: "Description  100  12,500.00  1,250,000.00" */
    if (preg_match(
        '/^(.{4,160}?)\s+(\d{1,5})\s+(' . $units . ')?\s*' . $cur . '([\d,]+\.\d{2})\s+' . $cur . '([\d,]+\.\d{2})\s*$/i',
        $work,
        $m
    )) {
        $description = quote_clean_item_description($m[1]);
        if ($description === '' || quote_is_summary_line($description) || !preg_match('/[A-Za-z]/', $description)) {
            return null;
        }
        $unitPrice = quote_parse_money($m[4]);
        $amount = quote_parse_money($m[5]);
        if ($unitPrice === null || $amount === null) {
            return null;
        }
        return [
            'description' => $description,
            'qty'         => (float) $m[2],
            'unit'        => trim((string) ($m[3] ?? '')),
            'unit_price'  => round($unitPrice, 2),
            'amount'      => round($amount, 2),
        ];
    }

    /* Numbered lump sum: "1. Description ..... 1,250,000.00" */
    if (preg_match('/^\d{1,2}[.)]\s+(.+?)\s{2,}' . $cur . '([\d,]+\.\d{2})\s*$/i', $work, $m)) {
        $description = quote_clean_item_description($m[1]);
        if ($description === '' || quote_is_summary_line($description)) {
            return null;
        }
        $amount = quote_parse_money($m[2]);
        if ($amount === null) {
            return null;
        }
        return [
            'description' => $description,
            'qty'         => 1.0,
            'unit'        => 'lot',
            'unit_price'  => round($amount, 2),
            'amount'      => round($amount, 2),
        ];
    }

    return null;
}

function quote_parse_items(string $text): array
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = str_replace("\xC2\xA0", ' ', $text);
    $items = [];
    $map = null;
    $seen = [];

    foreach (explode("\n", $text) as $rawLine) {
        $line = rtrim($rawLine);
        if (trim($line) === '') {
            $map = null;
            continue;
        }

        if (str_contains($line, '|')) {
            $cells = array_map('trim', explode('|', trim($line)));
            while ($cells && end($cells) === '') {
                array_pop($cells);
            }
            if (!$cells || count(array_filter($cells, static fn($c): bool => $c !== '')) === 0) {
                continue;
            }
            if (quote_is_separator_row($cells)) {
                continue;
            }
            $header = quote_item_header_map($cells);
            if ($header !== null) {
                $map = $header;
                continue;
            }
            $first = strtolower((string) ($cells[0] ?? ''));
            if (preg_match('/^(?:sub[\s\-]*total|grand\s+total|total\b|vat\b|tax\b|discount\b|amount\s+due|balance\s+due|note|terms|delivery|payment|validity)/', trim($first))) {
                $map = null;
                continue;
            }
            $item = quote_item_from_cells($cells, $map);
        } else {
            $item = quote_item_from_plain_line($line);
        }

        if ($item === null) {
            continue;
        }
        $key = strtolower($item['description']) . '|' . quote_format_number($item['qty']) . '|'
            . quote_format_number($item['unit_price']) . '|' . quote_format_number($item['amount']);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $items[] = $item;
        if (count($items) >= 200) {
            break;
        }
    }

    return $items;
}

/**
 * Item editor text: one item per line, pipe separated.
 *   Description | qty | unit | unit price | amount
 */
function quote_items_to_text(array $items): string
{
    $lines = [];
    foreach ($items as $item) {
        $description = str_replace(['|', "\r", "\n"], ['/', ' ', ' '], (string) ($item['description'] ?? ''));
        $lines[] = implode(' | ', [
            $description,
            quote_format_number(isset($item['qty']) ? (float) $item['qty'] : 1.0),
            (string) ($item['unit'] ?? ''),
            quote_format_number(isset($item['unit_price']) ? (float) $item['unit_price'] : null),
            quote_format_number(isset($item['amount']) ? (float) $item['amount'] : null),
        ]);
    }
    return implode("\n", $lines);
}

/** Read the item editor back. Tolerates 3-5 pipe cells per row. */
function quote_items_from_editor_text(string $text): array
{
    $items = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $cells = array_map('trim', explode(str_contains($line, '|') ? '|' : "\t", $line));
        $n = count($cells);
        if ($n >= 5) {
            $description = $cells[0];
            $qtyRaw = $cells[1];
            $unit = $cells[2];
            $priceRaw = $cells[3];
            $amountRaw = $cells[4];
        } elseif ($n === 4) {
            $description = $cells[0];
            $qtyRaw = $cells[1];
            $unit = '';
            $priceRaw = $cells[2];
            $amountRaw = $cells[3];
        } elseif ($n === 3) {
            $description = $cells[0];
            $qtyRaw = $cells[1];
            $unit = '';
            $priceRaw = '';
            $amountRaw = $cells[2];
        } else {
            continue;
        }
        $description = quote_clean_item_description($description);
        if ($description === '') {
            continue;
        }
        $qty = quote_parse_qty($qtyRaw);
        $qty = $qty !== null && $qty > 0 ? $qty : 1.0;
        $unitPrice = $priceRaw !== '' ? quote_parse_money($priceRaw) : null;
        $amount = $amountRaw !== '' ? quote_parse_money($amountRaw) : null;
        if ($unitPrice === null && $amount !== null) {
            $unitPrice = $qty > 0 ? $amount / $qty : null;
        }
        if ($amount === null && $unitPrice !== null) {
            $amount = $qty * $unitPrice;
        }
        if ($unitPrice === null && $amount === null) {
            continue;
        }
        $items[] = [
            'description' => $description,
            'qty'         => $qty,
            'unit'        => mb_substr(trim($unit), 0, 30),
            'unit_price'  => round((float) ($unitPrice ?? 0), 2),
            'amount'      => round((float) ($amount ?? 0), 2),
        ];
        if (count($items) >= 200) {
            break;
        }
    }
    return $items;
}
