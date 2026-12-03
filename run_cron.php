<?php
// run_cron.php — the Hostinger cron runs this file every minute:
//   php /home/USER/domains/kaidnews.com/public_html/APIKAIDNEWS/run_cron.php
// It runs every scheduled command of routes/console.php that is due (tasks:generate, alerts:push)
require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';

$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);

// كل الأوامر المجدولة في routes/console.php: توليد المهام وإرسال التنبيهات للهواتف
$kernel->call('schedule:run');
echo $kernel->output();

echo "Scheduled commands executed.\n";
