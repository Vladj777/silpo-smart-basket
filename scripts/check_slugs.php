<?php
$data = file_get_contents(
    'https://sf-ecom-api.silpo.ua/v1/uk/branches/1edb738b-b455-6944-8d14-1f5906476921/categories?limit=1000&offset=0'
);
$cats = json_decode($data, true)['items'] ?? [];

echo str_pad("SLUG", 50) . "НАЗВА\n";
echo str_repeat("-", 80) . "\n";

foreach ($cats as $c) {
    if (empty($c['parentId'])) {
        echo str_pad($c['slug'], 50) . $c['title'] . "\n";
    }
}
