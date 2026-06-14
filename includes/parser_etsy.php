<?php

class EtsyParser {

    // ── Detekce ──────────────────────────────────────────────────

    public static function detect(string $subject, string $from): bool {
        return (
            stripos($from, 'etsy.com') !== false ||
            stripos($subject, 'etsy') !== false ||
            preg_match('/prodeji\s+\d+\s+položk/iu', $subject) ||
            preg_match('/you\s+made\s+a\s+sale/iu', $subject)
        );
    }

    // ── Hlavní parsování ─────────────────────────────────────────

    public static function parse(string $subject, string $html, string $text): array {
        $result = [
            'order_number'   => null,
            'customer_name'  => null,
            'customer_email' => null, // Etsy nesdílí email zákazníka v notifikacích
            'items'          => [],
            'subtotal'       => null,
            'discount'       => null,
            'shipping'       => null,
            'total'          => null,
        ];

        // Pokud není plain text, převeď HTML — <br> a blokové tagy → \n, jinak splývají řádky
        if ($text) {
            $plain = $text;
        } else {
            $h = preg_replace('/<br\s*\/?>/i', "\n", $html);
            $h = preg_replace('/<\/(?:p|div|tr|li|td|th|h[1-6]|blockquote)>/i', "\n", $h);
            $plain = strip_tags(html_entity_decode($h, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        $plain = preg_replace('/[ \t]+/', ' ', $plain);
        $plain = preg_replace('/\n{3,}/', "\n\n", $plain);

        // Číslo objednávky
        if (preg_match('/(?:Číslo\s+vaší\s+objednávky\s+je|Your\s+order\s+number\s+is)\s*[:\-]?\s*(\d{8,12})/iu', $plain, $m)) {
            $result['order_number'] = $m[1];
        }

        // Jméno zákazníka — první neprázdný řádek po "Dodací adresa" / "Delivery address" / "Shipping address"
        // Etsy plain text obaluje labely hvězdičkami: "* Delivery address *"
        if (preg_match('/\*?\s*(?:Dodací\s+adresa|Delivery\s+address|Shipping\s+(?:address|to)|Ship\s+to)\s*\*?\s*:?\s*[\r\n]+\s*([\p{L}][^\r\n]{2,60})/ui', $plain, $m)) {
            $name = trim($m[1]);
            if (substr_count($name, ' ') >= 1 && mb_strlen($name) <= 80) {
                $result['customer_name'] = $name;
            }
        }

        $result['items'] = self::parseItems($plain);

        // Součty — hodnota může být na stejném nebo na dalším řádku ("Order total:\nEUR 23.00")
        $pc = self::priceCapture();
        $nl = '(?:\s*[\r\n]+\s*)?'; // volitelný přechod na nový řádek
        if (preg_match('/(?:Celkov[aá]\s+částka\s+objednávky|Order\s+total)\s*:' . $nl . $pc . '/iu', $plain, $m)) {
            $result['total'] = trim($m[1]);
        }
        if (preg_match('/(?:Dodání|Delivery|Shipping)\s*:' . $nl . $pc . '/iu', $plain, $m)) {
            $result['shipping'] = trim($m[1]);
        }
        if (preg_match('/(?:Celkem\s+za\s+položk[uy]|Item\s+total|Subtotal)\s*:' . $nl . $pc . '/iu', $plain, $m)) {
            $result['subtotal'] = trim($m[1]);
        }

        return $result;
    }

    // ── Parsování položek ────────────────────────────────────────

    private static function parseItems(string $text): array {
        $items = [];

        // Hranice položek — každá má "ID transakce: XXXX" nebo "Transaction ID: XXXX"
        preg_match_all('/(?:ID\s+transakce|Transaction\s+ID)\s*:\s*\d+/iu', $text, $txMatches, PREG_OFFSET_CAPTURE);

        if (empty($txMatches[0])) {
            $item = self::parseItemBlock($text);
            return $item ? [$item] : [];
        }

        foreach ($txMatches[0] as $idx => $match) {
            $txPos      = $match[1];
            $blockStart = max(0, $txPos - 1500);
            $blockEnd   = isset($txMatches[0][$idx + 1])
                ? $txMatches[0][$idx + 1][1]
                : min(strlen($text), $txPos + 400);
            $block = substr($text, $blockStart, $blockEnd - $blockStart);

            $item = self::parseItemBlock($block);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    private static function parseItemBlock(string $block): ?array {
        $color = null;
        $size  = null;
        $qty   = 1;
        $price = null;
        $name  = null;

        // Barva / Color
        if (preg_match('/Barva\s*:\s*([^\n]+)/iu', $block, $m)) {
            $color = trim($m[1]);
        } elseif (preg_match('/Colou?r\s*:\s*([^\n]+)/iu', $block, $m)) {
            $color = trim($m[1]);
        }

        // Velikost / Size — extrahuj kód velikosti, odstraň "(US písmeno)" apod.
        $sizeRaw = null;
        if (preg_match('/Velikost[^:\n]*:\s*([^\n]+)/iu', $block, $m)) {
            $sizeRaw = trim($m[1]);
        } elseif (preg_match('/(?:Size|Shirt\s*size)[^:\n]*:\s*([^\n]+)/iu', $block, $m)) {
            $sizeRaw = trim($m[1]);
        }
        if ($sizeRaw !== null) {
            if (preg_match('/\b(XS|S|M|L|XL|2XL|3XL|4XL|XXL|XXXL|\d{2,3}[-–]\d{2,3})\b/iu', $sizeRaw, $sm)) {
                $size = strtoupper($sm[1]);
            } else {
                $size = trim(preg_replace('/\s*\([^)]*\)\s*/', '', $sizeRaw));
            }
        }

        // Množství / Quantity
        if (preg_match('/Množství\s*:\s*(\d+)/iu', $block, $m)) {
            $qty = (int)$m[1];
        } elseif (preg_match('/Quantity\s*:\s*(\d+)/iu', $block, $m)) {
            $qty = (int)$m[1];
        }

        // Cena / Price (cena položky) — formát "19,00 EUR" nebo "€19.00"
        if (preg_match('/(?:Cena|Price)\s*:\s*' . self::priceCapture() . '/iu', $block, $m)) {
            $price = trim($m[1]);
        }

        // Název produktu — text bezprostředně před první vlastností
        $firstPropPos = strlen($block);
        foreach ([
            '/Barva\s*:/iu',
            '/Velikost[^:\n]*:/iu',
            '/Colou?r\s*:/iu',
            '/(?:Size|Shirt\s*size)[^:\n]*:/iu',
            '/Obchod\s*:/iu',
            '/ID\s+transakce/iu',
            '/Transaction\s+ID/iu',
        ] as $pat) {
            if (preg_match($pat, $block, $m, PREG_OFFSET_CAPTURE)) {
                $firstPropPos = min($firstPropPos, (int)$m[0][1]);
            }
        }

        $nameBlock = substr($block, 0, $firstPropPos);
        $lines     = array_values(array_filter(
            array_map('trim', explode("\n", $nameBlock)),
            fn($l) => mb_strlen($l) > 8
        ));

        // Přednost má řádek s klíčovým slovem produktu (hledáme od konce)
        $productKw = '/(?:tričko|košile|mikina|kšiltovka|tílko|taška|podložka|shirt|hoodie|cap|t-shirt|baby\s+tee|crop\s+top)/iu';
        foreach (array_reverse($lines) as $line) {
            if (preg_match($productKw, $line)) {
                $name = $line;
                break;
            }
        }

        // Fallback: poslední řádek mimo navigační obsah
        if ($name === null) {
            $skipPat = '/^(?:\d{4,}$|Gratuluji|Congratulations|Podrobnosti|Order\s+details|Způsob|Dodací|Shipping\s+address|Prodávejte|Zjistěte|Dvakrát|Mezinárodní|Pokud\s+máte|Zásady|Program\s+ochrany)/iu';
            foreach (array_reverse($lines) as $line) {
                if (!preg_match($skipPat, $line)) {
                    $name = $line;
                    break;
                }
            }
        }

        if ($name === null && $price === null) {
            return null;
        }

        return [
            'raw_name'     => $name ?? '',
            'product_name' => $name ?? '',
            'color'        => $color,
            'size'         => $size,
            'quantity'     => $qty,
            'price'        => $price,
        ];
    }

    // Regex fragment pro cenu — "€19.00", "EUR 19.00" nebo "19,00 EUR"
    private static function priceCapture(): string {
        return '((?:€|\$|£) *[\d,.]+|(?:EUR|CZK|USD) *[\d,.]+|[\d,.]+\s*(?:EUR|Kč|CZK|USD|\$|€|£))';
    }
}
