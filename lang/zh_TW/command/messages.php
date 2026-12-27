<?php

return [
    'user' => [
        'search_users' => '輸入使用者名稱、使用者 ID 或電子郵件位址',
        'select_search_user' => '要刪除的使用者 ID（輸入 \'0\' 以重新搜尋）',
        'deleted' => '已成功從面板刪除使用者。',
        'confirm_delete' => '您確定要從面板刪除此使用者嗎？',
        'no_users_found' => '找不到符合所提供搜尋字詞的使用者。',
        'multiple_found' => '找到該使用者的多個帳戶，由於使用了 --no-interaction 標記，無法刪除使用者。',
        'ask_admin' => '此使用者是管理員嗎？',
        'ask_email' => '電子郵件位址',
        'ask_username' => '使用者名稱',
        'ask_password' => '密碼',
        'ask_password_tip' => '如果您想建立帳戶並將隨機密碼透過電子郵件寄給使用者，請重新執行此指令（CTRL+C）並加上 `--no-password` 參數。',
        'ask_password_help' => '密碼長度必須至少為 8 個字元，並包含至少一個大寫字母與數字。',
        '2fa_help_text' => '如果已啟用，此指令將停用使用者帳戶的雙重驗證。這僅應在使用者無法登入帳戶時，作為帳戶復原指令使用。如果這不是您想要執行的操作，請按 CTRL+C 退出此程序。',
        '2fa_disabled' => '已為 :email 停用雙重身分驗證。',
    ],
    'schedule' => [
        'output_line' => '正在為 `:schedule` (:id) 的第一個任務分派作業。',
    ],
    'maintenance' => [
        'deleting_service_backup' => '正在刪除服務備份檔案 :file。',
    ],
    'server' => [
        'rebuild_failed' => '節點「:node」上「:name」(#:id) 的重建請求失敗，錯誤為：:message',
        'reinstall' => [
            'failed' => '節點「:node」上「:name」(#:id) 的重新安裝請求失敗，錯誤為：:message',
            'confirm' => '您即將對一組伺服器進行重新安裝。您希望繼續嗎？',
        ],
        'power' => [
            'confirm' => '您即將對 :count 台伺服器執行 :action 操作。您希望繼續嗎？',
            'action_failed' => '節點「:node」上「:name」(#:id) 的電源操作請求失敗，錯誤為：:message',
        ],
    ],
    'environment' => [
        'env_locked' => ':key 已在伺服器環境中設定，其優先級永遠高於 .env，因此未儲存。',
        'mail' => [
            'ask_smtp_host' => 'SMTP 主機（例如 smtp.gmail.com）',
            'ask_smtp_port' => 'SMTP 連接埠',
            'ask_smtp_username' => 'SMTP 使用者名稱',
            'ask_smtp_password' => 'SMTP 密碼',
            'ask_mailgun_domain' => 'Mailgun 網域',
            'ask_mailgun_endpoint' => 'Mailgun 端點',
            'ask_mailgun_secret' => 'Mailgun 秘密金鑰',
            'ask_mandrill_secret' => 'Mandrill 秘密金鑰',
            'ask_postmark_username' => 'Postmark API 金鑰',
            'ask_driver' => '應使用哪個驅動程式來傳送電子郵件？',
            'ask_mail_from' => '寄件者電子郵件位址',
            'ask_mail_name' => '電子郵件應顯示的寄件者名稱',
            'ask_scheme' => '郵件傳送方式',
        ],
    ],
];
