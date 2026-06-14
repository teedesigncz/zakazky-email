<?php

class ShopifyParser {

    // ── Detekce ──────────────────────────────────────────────────

    public static function detect(string $subject, string $from): bool {
        // Odstranit prefix "Fwd:" pro detekci
        $cleanSubject = preg_replace('/^(?:Fwd?|Re|Přeposlat):\s*/iu', '', $subject);
        return (
            stripos($from, 'shopify') !== false ||
            preg_match('/objednávka\s+#?\d+/iu', $cleanSubject) ||
            preg_match('/nová\s+objednávka/iu', $cleanSubject) ||
            preg_match('/new\s+order/iu', $cleanSubject) ||
            preg_match('/order\s+confirmation/iu', $cleanSubject) ||
            preg_match('/potvrzení\s+objednávky/iu', $cleanSubject)
        );
    }

    // ── Hlavní parsování ─────────────────────────────────────────

    public static function parse(string $subject, string $html, string $text): array {
        $result = [
            'order_number'   => null,
            'customer_name'  => null,
            'customer_email' => null,
            'items'          => [],
            'subtotal'       => null,
            'discount'       => null,
            'shipping'       => null,
            'total'          => null,
        ];

        // Číslo objednávky ze subject (formát: "#1234" nebo "Objednávka 1234")
        if (preg_match('/objednávka\s+#?(\d+)/iu', $subject, $m)) {
            $result['order_number'] = $m[1];
        } elseif (preg_match('/#(\d+)/u', $subject, $m)) {
            $result['order_number'] = $m[1];
        }

        // HTML parser — nevypisuje hodnoty které už byly nalezeny ze subject
        if ($html) {
            $fromHtml = self::parseHtml($html);
            foreach ($fromHtml as $k => $v) {
                if (($result[$k] === null || $result[$k] === []) && $v !== null && $v !== []) {
                    $result[$k] = $v;
                }
            }
        }

        // Textový fallback — email zákazníka a číslo objednávky
        $plainSource = $text ?: strip_tags($html);
        if (!$result['order_number'] && preg_match('/#(\d{3,})/u', $plainSource, $m)) {
            $result['order_number'] = $m[1];
        }
        if (!$result['customer_email']) {
            if (preg_match('/[\w.+\-]+@[\w.\-]+\.[a-z]{2,}/i', $plainSource, $m)) {
                if (stripos($m[0], 'shopify') === false && stripos($m[0], 'noreply') === false) {
                    $result['customer_email'] = $m[0];
                }
            }
        }

        return $result;
    }

    // ── HTML parsování ───────────────────────────────────────────

    private static function parseHtml(string $html): array {
        $result = [
            'order_number'   => null,
            'customer_name'  => null,
            'customer_email' => null,
            'items'          => [],
            'subtotal'       => null,
            'discount'       => null,
            'shipping'       => null,
            'total'          => null,
        ];

        libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8">' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        $xpath = new DOMXPath($doc);

        $fullText = $doc->textContent;

        // Číslo objednávky — hledáme jen u slova "Objednávka" nebo "Order"
        if (preg_match('/(?:objednávka|order\s+#?)\s*#?(\d{3,})/iu', $fullText, $m)) {
            $result['order_number'] = $m[1];
        }

        // Email zákazníka (ne shopify, ne noreply)
        if (preg_match_all('/[\w.+\-]+@[\w.\-]+\.[a-z]{2,}/i', $fullText, $matches)) {
            foreach ($matches[0] as $email) {
                if (stripos($email, 'shopify') === false && stripos($email, 'noreply') === false) {
                    $result['customer_email'] = $email;
                    break;
                }
            }
        }

        // Jméno zákazníka — Shopify formát: "Zákazník {jméno} zadal objednávku"
        if (preg_match('/Zákazník\s+(.+?)\s+zadal\s+objednávku/iu', $fullText, $m)) {
            $result['customer_name'] = trim($m[1]);
        }
        // Anglický fallback: "Customer {name} placed order" nebo adresní sekce
        elseif (preg_match('/Customer\s+(.+?)\s+placed\s+(?:an?\s+)?order/iu', $fullText, $m)) {
            $result['customer_name'] = trim($m[1]);
        }
        elseif (preg_match(
            '/(?:Shipping\s+address|Doručovací\s+adresa|Billing\s+address|Fakturační\s+adresa)\s*\n?\s*([A-ZÁČĎÉĚÍŇÓŘŠŤÚŮÝŽ][^\n]{2,40})/u',
            $fullText, $m
        )) {
            $name = trim($m[1]);
            if (substr_count($name, ' ') >= 1 && strlen($name) <= 60) {
                $result['customer_name'] = $name;
            }
        }

        // Položky — projdi tabulky, hledej řádky produktů
        $rows = $xpath->query('//table//tr');
        if ($rows) {
            foreach ($rows as $row) {
                $cells = $xpath->query('.//td', $row);
                if (!$cells || $cells->length < 2) continue;

                $cellTexts = [];
                foreach ($cells as $cell) {
                    $cellTexts[] = trim(preg_replace('/\s+/', ' ', $cell->textContent));
                }

                $first = $cellTexts[0] ?? '';
                $last  = $cellTexts[count($cellTexts) - 1] ?? '';

                // Přeskočit řádky bez ceny a řádky s celkovými součty
                if (!preg_match('/[\d]+[\.,]\d{2}|Kč|CZK|EUR|\$|€/u', $last)) continue;
                if (preg_match('/^[\d\s.,€$£KčCZEUR]+$/u', $first))            continue;
                if (preg_match('/subtotal|celkem|doprava|shipping|discount|sleva|total|mezisoučet|daň|tax/iu', $first)) continue;

                // Množství ze vzoru "× N" nebo samostatné číslo ve sloupci
                $qty = 1;
                foreach ($cellTexts as $ct) {
                    if (preg_match('/[×xX]\s*(\d+)/u', $ct, $qm)) {
                        $qty = (int)$qm[1];
                        break;
                    }
                }

                // Přeskočit řádky expedice/dopravy
                if (preg_match('/^(?:expedice|doprava|shipping|doručení|postage|delivery)$/iu', trim($first))) continue;

                $price = self::extractPrice($last);
                if ($first && $price !== null) {
                    $parsed = self::parseItemName($first);
                    $result['items'][] = [
                        'raw_name'     => $first,
                        'product_name' => $parsed['name'],
                        'color'        => $parsed['color'],
                        'size'         => $parsed['size'],
                        'quantity'     => $qty,
                        'price'        => $price,
                    ];
                }
            }
        }

        // Součty — regex přes celý text
        $pricePatterns = [
            'total'    => '/(?:celkem|grand\s+total|total\s+price|order\s+total)\s*[:\-]?\s*([\d\s,.]+\s*(?:Kč|CZK|EUR|USD|\$|€|£))/iu',
            'subtotal' => '/(?:mezisoučet|subtotal)\s*[:\-]?\s*([\d\s,.]+\s*(?:Kč|CZK|EUR|USD|\$|€|£))/iu',
            'discount' => '/(?:sleva|discount|coupon)\s*[:\-]?\s*(-?[\d\s,.]+\s*(?:Kč|CZK|EUR|USD|\$|€|£))/iu',
            'shipping' => '/(?:doprava|shipping|doručení|postage)\s*[:\-]?\s*([\d\s,.]+\s*(?:Kč|CZK|EUR|USD|\$|€|£|zdarma|free))/iu',
        ];
        foreach ($pricePatterns as $key => $pattern) {
            if (preg_match($pattern, $fullText, $m)) {
                $result[$key] = trim($m[1]);
            }
        }

        return $result;
    }

    /**
     * Z raw názvu položky (kde jsou smíchány název, cena, množství, varianta)
     * vytáhne čistý název produktu, barvu a velikost.
     * Vstup: "Tričko s nápisem Six Seven 350,00 Kč × 1 Bílá / XXL / Unisex 350,00 Kč"
     */
    private static function parseItemName(string $raw): array {
        // Odstraň cenové vzory (350,00 Kč, €12.50, ...)
        $clean = preg_replace('/[\d\s]+[,.]\d{2}\s*(?:Kč|CZK|EUR|USD|\$|€|£)/u', ' ', $raw);
        $clean = preg_replace('/(?:Kč|CZK|EUR|USD|\$|€|£)\s*[\d\s]+[,.]\d{2}/u', ' ', $clean);
        // Odstraň vzor množství "× N"
        $clean = preg_replace('/[×xX]\s*\d+/u', ' ', $clean);
        $clean = trim(preg_replace('/\s+/', ' ', $clean));

        $productName = $clean;
        $color       = null;
        $size        = null;

        // Hledej variantu ve formátu "Barva / Velikost" nebo "Barva / Velikost / Typ"
        // Varianta bývá na konci za názvem produktu
        if (preg_match('/^(.+?)\s{2,}(.+\/[^\/]+)$/u', $clean, $m)
            || preg_match('/^(.+?)\s+([A-ZÁČĎÉĚÍŇÓŘŠŤÚŮÝŽ]\w+\s*\/\s*\w+.*)$/u', $clean, $m)) {
            $productName  = trim($m[1]);
            $variantParts = array_map('trim', explode('/', $m[2]));
            $sizePattern  = '/^(?:XS|S|M|L|XL|2XL|3XL|4XL|XXL|XXXL|\d+[-–]\d+|\d+\s*(?:let|cm|m))$/iu';
            $skipWords    = ['unisex', 'dámské', 'pánské', 'dětské', 'women', 'men', 'kids'];
            foreach ($variantParts as $part) {
                $part = trim($part);
                if (!$part) continue;
                if (preg_match($sizePattern, $part)) {
                    $size = $part;
                } elseif (!in_array(mb_strtolower($part), $skipWords) && !$color) {
                    $color = $part;
                }
            }
        }

        return ['name' => $productName, 'color' => $color, 'size' => $size];
    }

    private static function extractPrice(string $text): ?string {
        if (preg_match('/([\d\s,.]+\s*(?:Kč|CZK|EUR|USD|\$|€|£))/u', $text, $m)) {
            return trim($m[1]);
        }
        if (preg_match('/([€$£]\s*[\d\s,.]+)/u', $text, $m)) {
            return trim($m[1]);
        }
        return null;
    }
}
