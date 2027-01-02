<?php

return [
    'nav_title' => 'Webhook',
    'model_label' => 'Webhook',
    'model_label_plural' => 'Webhook',
    'endpoint' => '端點',
    'endpoint_not_allowed' => '端點必須是 http 或 https URL，且不得位於私有網路上。您自己網路上的主機可透過 .env 檔案中的 APP_WEBHOOK_ALLOWED_HOSTS 允許。',
    'description' => '說明',
    'name' => '名稱',
    'type' => '類型',
    'server' => '伺服器',
    'scope' => [
        'global' => '全域',
        'server' => '伺服器',
    ],
    'tabs' => [
        'global' => '全域 Webhook',
        'server' => '伺服器 Webhook',
    ],
    'information' => '資訊',
    'payload' => 'Payload',
    'events' => '事件',
    'no_webhooks' => '沒有 Webhook',
    'help' => '說明',
    'help_text' => '您必須將變數名稱包裹在 {{ }} 之間，例如，如果您想從 API 取得名稱，您可以使用 {{name}}。',
    'test_now' => '立即測試',
    'table' => [
        'description' => '說明',
        'endpoint' => '端點',
    ],
    'headers' => '標頭',
    'regular' => '一般',
    'reset_headers' => '重設標頭',
    'unavailable_type' => '不可用類型',
    'unavailable_type_option' => ':type（不可用）',
    'unavailable_type_text' => '此 Webhook 使用「:type」類型，該類型由未安裝或未啟用的外掛提供。它仍會以已儲存的承載資料觸發，但在該外掛重新可用前無法編輯。',
];
