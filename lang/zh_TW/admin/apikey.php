<?php

return [
    'title' => '應用程式 API 金鑰',
    'empty' => '沒有 API 金鑰',
    'whitelist' => '白名單 IPv4 位址',
    'whitelist_help' => '可以限制 API 金鑰僅能從特定的 IPv4 位址運作。每個位址請各佔一行。',
    'whitelist_placeholder' => '範例：127.0.0.1 或 192.168.1.1',
    'description' => '說明',
    'description_help' => '此金鑰用途的簡短說明。',
    'return_to' => '按下「建立」後，此金鑰會傳送至 :host。',
    'return_failed' => '金鑰已建立，但無法傳送至 :host。請改從這裡複製並貼到該處。',
    'created' => 'API 金鑰已建立。請立即複製，之後只有 root 管理員能再次查看。',
    'nav_title' => 'API 金鑰',
    'model_label' => '應用程式 API 金鑰',
    'model_label_plural' => '應用程式 API 金鑰',
    'table' => [
        'key' => '金鑰',
        'description' => '說明',
        'last_used' => '上次使用',
        'created' => '建立時間',
        'created_by' => '建立者',
        'never_used' => '從未使用',
    ],
    'permissions' => [
        'all' => '設定所有權限',
        'all_description' => '快速將下方所有權限設定為相同等級。',
        'none' => '無',
        'read' => '讀取',
        'read_write' => '讀取與寫入',
    ],
];
