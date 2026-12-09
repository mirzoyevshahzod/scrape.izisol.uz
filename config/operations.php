<?php

/*
|--------------------------------------------------------------------
| "Boshqaruv" sahifasidagi amallar
|--------------------------------------------------------------------
|
| Har bir amal queue orqali (RunOperationJob, "operations" navbati)
| ketma-ket ishga tushiriladigan artisan buyruqlari ro'yxati.
|
| 'date' => true bo'lgan amallar ishga tushirishdan oldin kunni so'raydi;
| tanlangan kun har bir buyruqqa --date=YYYY-MM-DD sifatida beriladi.
| 'fields' — qo'shimcha tanlovlar (App\Support\Operations\OperationFields).
|
| Qoldau checkpoint'lari routes/console.php'dagi
| soatlik jadval bilan umumiy — "Barcha scraping" tugmasi aynan jadvaldagi
| buyruqlarni ishga tushiradi.
|
*/

$qoldauCheckpoints = [
    'Kazakhstan - Russia',
    'Kazakhstan - Uzbekistan',
    'Kazakhstan - China',
    'Kazakhstan - Kyrgyzstan',
];


return [

    'qoldau_checkpoints' => $qoldauCheckpoints,

    'operations' => [
        'crm-check' => [
            'label' => 'CRM API tekshiruvi',
            'description' => 'EGS CRM API kaliti va ulanishni tekshiradi, import granitsalari ro\'yxatini chiqaradi.',
            'icon' => 'fa-plug',
            'permission' => 'operation.crm-check',
            'commands' => [
                ['crm:ping', []],
            ],
        ],

        'pipeline' => [
            'label' => 'Pipeline',
            'description' => 'Tanlangan kun fayllari bilan warehouse import/export, merge va yakuniy fayl (qozoq:warehouse-pipeline).',
            'icon' => 'fa-project-diagram',
            'permission' => 'operation.pipeline',
            'date' => true,
            'commands' => [
                ['qozoq:warehouse-pipeline', []],
            ],
        ],

        'telegram' => [
            'label' => 'Telegram\'ga yuborish',
            'description' => 'Tanlangan kun fayllarini (hammasini yoki bittasini) Manager ustuni bilan Telegram chat\'larga yuboradi.',
            'icon' => 'fa-paper-plane',
            'permission' => 'operation.telegram',
            'date' => true,
            'fields' => [
                'only' => [
                    'type' => 'select',
                    'label' => 'Qaysi fayl?',
                    'empty' => 'Hammasi',
                    'option' => '--only',
                    'choices' => [\App\Console\Commands\SendDailyFilesToTelegram::class, 'fileChoices'],
                ],
                'force' => [
                    'type' => 'checkbox',
                    'label' => 'Bugun yuborilgan bo\'lsa ham qayta yuborish',
                    'tag' => 'qayta',
                    'option' => '--force',
                ],
            ],
            'commands' => [
                ['telegram:send-daily-files', []],
            ],
        ],

        'crm-import' => [
            'label' => 'CRM import',
            'description' => 'Tanlangan kun fayllarini (Kazakhstan-Russia, Turkey, Zitic, Declarant) formatlab, Zanjeer CRM\'ga import qiladi (crm:daily-import).',
            'icon' => 'fa-file-import',
            'permission' => 'operation.crm-import',
            'date' => true,
            'commands' => [
                ['crm:daily-import', []],
            ],
        ],

        // Mintrans Avtoraqam sahifasidan (fayl yuklab) ishga tushiriladi — Boshqaruv'da ko'rinmaydi
        'mintrans' => [
            'label' => 'Mintrans Avtoraqam',
            'description' => 'Excel\'dagi O\'zbekiston avtoraqamlari bo\'yicha Mintrans ma\'lumotlari va korxona nomlarini formatlash.',
            'icon' => 'fa-id-card',
            'permission' => 'page.mintrans-auto',
            'hidden' => true,
            'timeout' => 28800, // 8 soat: katta fayl (~7 600 raqam) 1–3-bosqichlarda ~4.5 soat
            'commands' => [
                ['mintrans:scrape', ['file' => '{file}', '--output' => '{result}', '--run' => '{run}', '--skip-known-missing' => '{skip_missing}', '--skip-known-found' => '{skip_found}', '--plates-output' => '{plates}', '--resume' => '{resume}']],
                ['mintrans:clean-names', ['file' => '{result}']],
                ['mintrans:inn', ['file' => '{result}', '--run' => '{run}']],
            ],
        ],

        // Mintrans Avtoraqam sahifasi, "2-bosqichdan": ma'lumoti bor Excel'da nomlarni formatlash + INN
        'mintrans-names' => [
            'label' => 'Korxona nomlari va INN',
            'description' => 'Yuklangan Excel\'dagi korxona nomlarini OOO "NOMI" ko\'rinishiga keltirib, orginfo.uz\'dan INN qo\'shish (Mintrans\'ga so\'rov yuborilmaydi).',
            'icon' => 'fa-spell-check',
            'permission' => 'page.mintrans-auto',
            'hidden' => true,
            'timeout' => 28800, // 8 soat: katta fayl (~7 600 raqam) 1–3-bosqichlarda ~4.5 soat
            'commands' => [
                ['mintrans:clean-names', ['file' => '{file}', '--output' => '{result}']],
                ['mintrans:inn', ['file' => '{result}', '--run' => '{run}']],
            ],
        ],

        // Mintrans Avtoraqam sahifasi, "Faqat 3-bosqich": nomlari formatlangan Excel'ga orginfo.uz'dan INN
        'mintrans-inn' => [
            'label' => 'INN qo\'shish',
            'description' => 'Yuklangan Excel\'dagi korxona nomlari bo\'yicha orginfo.uz\'dan INN topib, auto_import_template formatiga keltirish.',
            'icon' => 'fa-hashtag',
            'permission' => 'page.mintrans-auto',
            'hidden' => true,
            'timeout' => 28800, // 8 soat: katta fayl (~7 600 raqam) 1–3-bosqichlarda ~4.5 soat
            'commands' => [
                ['mintrans:inn', ['file' => '{file}', '--output' => '{result}', '--run' => '{run}']],
            ],
        ],

        // Mintrans Avtoraqam sahifasi, "Topilgan raqamlar bazasi": tayyor Excel'dagi topilgan raqamlarni bazaga yuklash
        'mintrans-import' => [
            'label' => 'Topilgan raqamlarni bazaga yuklash',
            'description' => 'Tayyor natija Excel\'idagi (masalan 3-bosqichdan keyingi) avtoraqamlar va ularning ma\'lumotini bazaga yozadi — 1-bosqich ularni qayta so\'ramaydi.',
            'icon' => 'fa-database',
            'permission' => 'page.mintrans-auto',
            'hidden' => true,
            'timeout' => 3600,
            'commands' => [
                ['mintrans:import-found', ['file' => '{file}', '--overwrite' => '{overwrite}', '--run' => '{run}']],
            ],
        ],

        // Kompaniya tekshiruvi sahifasidan (fayl yuklab) ishga tushiriladi — Boshqaruv'da ko'rinmaydi
        'company-check' => [
            'label' => 'Kompaniya tekshiruvi',
            'description' => 'Excel\'dagi avtoraqamlar kompaniyasini Mintrans\'dagi amaldagi litsenziya bilan solishtirib, farq qilganlarini auto_import_template formatida chiqarish.',
            'icon' => 'fa-building-circle-check',
            'permission' => 'page.company-check',
            'hidden' => true,
            // 8 soat (queue retry_after 30000 dan kichik): ~32 ming raqam ~5 soat; uzilsa "Davom ettirish"
            'timeout' => 28800,
            'commands' => [
                ['company-check:mintrans', ['file' => '{file}', '--run' => '{run}', '--resume' => '{resume}']],
                ['company-check:inn', ['--run' => '{run}']],
                ['company-check:export', ['--run' => '{run}', '--output' => '{result}']],
            ],
        ],

        // "Ngrok'ga yuborish" sahifasidan ishga tushiriladi — Boshqaruv'da ko'rinmaydi.
        // {url} — bosilgan paytda saqlangan domen; har bir buyruq recordlarni shu manzilga yuboradi.
        'checkpoint-send' => [
            'label' => 'Ngrok\'ga yuborish',
            'description' => 'Qozoq (Qoldau), Belarus, Zitic va Turkiya navbatlarini scraping qilib, recordlarni ngrok URL\'ga yuboradi.',
            'icon' => 'fa-satellite-dish',
            'permission' => 'page.checkpoint-send',
            'hidden' => true,
            'timeout' => 14400, // 4 soat: Qoldau'ning barcha sahifalari uzoq davom etishi mumkin
            'commands' => [
                ['qozoq:scrape', ['--api-url' => '{url}']],
                ['scrape:belarus-queue', ['--api-url' => '{url}']],
                ['scrape:zitic-command', ['--api-url' => '{url}']],
                ['scrape:turkey-command', ['--api-url' => '{url}']],
            ],
        ],

        // Spot.uz tadbirlari sahifasidagi "Qidirish" tugmasi — Boshqaruv'da ko'rinmaydi
        'spot-events' => [
            'label' => 'Spot.uz tadbirlari',
            'description' => 'spot.uz/ru/events\'dan kalit so\'zlarga mos yangi tadbirlarni topib, Telegram\'ga yuborish.',
            'icon' => 'fa-calendar-days',
            'permission' => 'page.spot-events',
            'hidden' => true,
            'timeout' => 900,
            'commands' => [
                ['spot:events', []],
            ],
        ],

        'scraping' => [
            'label' => 'Barcha scraping',
            'description' => 'Qoldau (4 ta), Zitic va Turkiya scraping\'ini ketma-ket ishga tushiradi. Belarus (Declarant) navbati endi captcha\'li brauzer orqali keladi (belarus:queue-sync).',
            'icon' => 'fa-spider',
            'permission' => 'operation.scraping',
            'commands' => [
                ...array_map(fn ($checkpoint) => ['qoldau:scrape', ['checkpoint' => $checkpoint]], $qoldauCheckpoints),
                ['scrape:zitic-html', []],
                ['scrape:html', []],
            ],
        ],
    ],

];
