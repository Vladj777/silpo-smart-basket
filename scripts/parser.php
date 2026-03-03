<?php
declare(strict_types=1);

// ── CONFIG ──────────────────────────────────────────────────────
const BRANCH_ID   = '1edb738b-b455-6944-8d14-1f5906476921';
const BRANCH_NAME = 'Харків, просп. Свободи Людвіга, 30';
const MIN_DISCOUNT = 1;       // мінімальна знижка %
const PAUSE_MS     = 300;     // пауза між запитами (мілісекунди)
const OUTPUT_FILE  = __DIR__ . '/memory/silpo_discounts.md';
const API_BASE     = 'https://sf-ecom-api.silpo.ua/v1/uk/branches/' . BRANCH_ID;

const SKIP_SLUGS = [
    // Шкідливе харчування
    'alkogol-22',                           // Алкоголь
    'sygarety-stiky-zhuiky-4384',           // Сигарети
//    'solodoshchi-498',                      // Солодощі
//    'sneky-ta-chypsy-5016',                 // Снеки та чипси
//    'napoi-52',                             // Напої (соки, газовані)

    // Нерелевантне для продуктової корзини
    'kvity-tovary-dlia-sadu-ta-gorodu-476', // Квіти/сад
    'dlia-tvaryn-653',                      // Товари для тварин
//    'dytiachi-tovary-449',                  // Дитячі товари
    'aptechka-zdorov-ia-5263',              // Аптека
//    'bady-5222',                            // БАДи
//    'dlia-domu-567',                        // Для дому
];

// ── HTTP HELPER ──────────────────────────────────────────────────
function apiGet(string $url, array $params = []): ?array
{
    if ($params) {
        $url .= '?' . http_build_query($params);
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Content-Type: application/json',
        ],
    ]);

    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($body === false || $code !== 200) {
        return null;
    }

    return json_decode($body, true);
}

// ── ОТРИМАТИ ВСІ СТОРІНКИ ───────────────────────────────────────
function fetchAllPages(string $url, array $baseParams = [], int $pageSize = 1000): array
{
    $items  = [];
    $offset = 0;

    do {
        $params = array_merge($baseParams, ['limit' => $pageSize, 'offset' => $offset]);
        $data   = apiGet($url, $params);

        if (!$data || empty($data['items'])) {
            break;
        }

        $items  = array_merge($items, $data['items']);
        $total  = $data['total'] ?? 0;
        $offset += $pageSize;

    } while ($offset < $total);

    return $items;
}

// ── СТАРТ ────────────────────────────────────────────────────────
echo "✅ Магазин: " . BRANCH_NAME . "\n";
echo "   ID: " . BRANCH_ID . "\n\n";

if (!is_dir(__DIR__ . '/memory')) {
    mkdir(__DIR__ . '/memory', 0755, true);
}

// ── КАТЕГОРІЇ ────────────────────────────────────────────────────
echo "📂 Завантажуємо категорії...\n";

$allCategories = fetchAllPages(API_BASE . '/categories');

// Тільки root-категорії без заборонених
$rootCats = array_filter($allCategories, function ($cat) {
    if (!empty($cat['parentId'])) {
        return false;
    }

    return array_all(SKIP_SLUGS, fn($skip) => !str_contains($cat['slug'] ?? '', $skip));
});

echo "Категорій до парсингу: " . count($rootCats) . "\n\n";
echo "⏳ Парсимо товари...\n\n";

// ── ПАРСИНГ ТОВАРІВ ──────────────────────────────────────────────
$results = [];

foreach ($rootCats as $cat) {
    $slug  = $cat['slug'];
    $title = $cat['title'];

    $params = [
        'limit'                   => 200,
        'offset'                  => 0,
        'category'                => $slug,
        'includeChildCategories'  => 'true',
        'sortBy'                  => 'promotion',
        'sortDirection'           => 'desc',
    ];

    $data = apiGet(API_BASE . '/products', $params);

    if (!$data) {
        echo "  ⚠️  {$title}: помилка запиту\n";
        continue;
    }
//    print_r($data);
//    die();

    $allProducts = $data['items'] ?? [];
    $total       = $data['total'] ?? 0;

    // Якщо товарів більше ніж limit — докачуємо
    $offset = 200;
    while ($offset < $total) {
        $params['offset'] = $offset;
        $more = apiGet(API_BASE . '/products', $params);
        if (!$more || empty($more['items'])) break;
        $allProducts = array_merge($allProducts, $more['items']);
        $offset += 200;
        usleep(PAUSE_MS * 1000);
    }

    // Фільтруємо тільки акційні
    $discounted = [];
    foreach ($allProducts as $p) {
        $price    = (float)($p['price'] ?? 0);
        $oldPrice = (float)($p['oldPrice'] ?? 0);

        if ($oldPrice > 0 && $oldPrice > $price) {
            $pct = (int)round((1 - $price / $oldPrice) * 100);
            if ($pct >= MIN_DISCOUNT) {
                $discounted[] = [
                    'name'      => $p['title'] ?? '',
                    'price'     => $price,
                    'old_price' => $oldPrice,
                    'discount'  => $pct,
                    'slug'      => $p['slug'] ?? '',
                ];
            }
        }
    }

    if (empty($discounted)) {
        $pad = str_pad($title, 35);
        echo "  ⬜ {$pad} немає знижок\n";
    } else {
        // Сортуємо по знижці
        usort($discounted, fn($a, $b) => $b['discount'] - $a['discount']);

        $minD = min(array_column($discounted, 'discount'));
        $maxD = max(array_column($discounted, 'discount'));
        $cnt  = count($discounted);
        $tot  = count($allProducts);
        $results[] = [
            'title'            => $title,
            'slug'             => $slug,
            'total'            => $tot,
            'discounted_count' => $cnt,
            'min_discount'     => $minD,
            'max_discount'     => $maxD,
            'products'         => $discounted,
        ];

        $pad = str_pad($title, 35);
        echo "  ✅ {$pad} {$cnt} акційних з {$tot}\n";
    }

    usleep(PAUSE_MS * 1000);
}

// ── ЗАПИС MARKDOWN ───────────────────────────────────────────────
echo "\n📝 Записуємо у " . OUTPUT_FILE . "...\n";

$now             = date('d.m.Y H:i');
$totalDiscounted = array_sum(array_column($results, 'discounted_count'));

$lines = [
    "# 🛒 Знижки Сільпо — {$now}",
    "**Філіал:** " . BRANCH_NAME . "  ",
    "**Категорій зі знижками:** " . count($results) . "  ",
    "**Всього акційних товарів:** {$totalDiscounted}  ",
    "**Мінімальна знижка у файлі:** від " . MIN_DISCOUNT . "%  ",
    "",
    "---",
    "",
    "## 📋 Зміст категорій",
    "",
    "| # | Категорія | Акційних | Знижки |",
    "|---|-----------|----------|--------|",
];

foreach ($results as $i => $r) {
    $num   = $i + 1;
    $lines[] = "| {$num} | [{$r['title']}](#{$r['slug']}) "
        . "| {$r['discounted_count']} з {$r['total']} "
        . "| -{$r['min_discount']}% … -{$r['max_discount']}% |";
}

$lines[] = "";
$lines[] = "---";
$lines[] = "";

foreach ($results as $r) {
    $lines[] = "## {$r['title']}";
    $lines[] = "*Акційних: {$r['discounted_count']} | Знижки: -{$r['min_discount']}% … -{$r['max_discount']}%*";
    $lines[] = "";
    $lines[] = "| Товар | Ціна | Було | Знижка |";
    $lines[] = "|-------|------|------|--------|";

    foreach ($r['products'] as $p) {
        $url     = "https://silpo.ua/product/{$p['slug']}";
        $lines[] = "| [{$p['name']}]({$url}) | {$p['price']} грн | {$p['old_price']} грн | -{$p['discount']}% |";
    }

    $lines[] = "";
    $lines[] = "---";
    $lines[] = "";
}

file_put_contents(OUTPUT_FILE, implode("\n", $lines));

$sizeKb = round(filesize(OUTPUT_FILE) / 1024, 1);
echo "\n✅ Готово! Збережено: " . OUTPUT_FILE . "\n";
echo "   Розмір файлу: {$sizeKb} KB\n";
echo "   Категорій: " . count($results) . " | Товарів зі знижками: {$totalDiscounted}\n";