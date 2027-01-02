<?php

return [
    'greeting' => '您好 :name！',

    'account_created' => [
        'subject' => '帳戶已建立',
        'body' => '您會收到這封電子郵件，是因為已在 :app 上為您建立了一個帳戶。',
        'username' => '使用者名稱：:username',
        'email' => '電子郵件：:email',
        'action' => '設定您的帳戶',
    ],

    'added_to_server' => [
        'subject' => '已新增至伺服器',
        'body' => '您已被新增為以下伺服器的子使用者，可讓您對該伺服器擁有特定控制權。',
        'server_name' => '伺服器名稱：:name',
        'action' => '造訪伺服器',
    ],

    'removed_from_server' => [
        'subject' => '已從伺服器移除',
        'body' => '您在以下伺服器的子使用者身分已被移除。',
        'server_name' => '伺服器名稱：:name',
        'action' => '造訪面板',
    ],

    'server_installed' => [
        'subject' => '伺服器已安裝',
        'body' => '您的伺服器已完成安裝，現在可供您使用。',
        'server_name' => '伺服器名稱：:name',
        'action' => '登入並開始使用',
    ],

    'backup_completed' => [
        'subject_success' => '備份完成',
        'subject_failed' => '備份失敗',
        'body_success' => '備份建立成功。',
        'body_failed' => '備份建立失敗。',
        'backup_name' => '備份名稱：:name',
        'server_name' => '伺服器名稱：:name',
        'action' => '檢視備份',
    ],

    'mail_tested' => [
        'subject' => '面板測試訊息',
        'body' => '這是面板郵件系統的測試。一切運作正常！',
    ],
];
