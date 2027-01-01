<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Doc 16 T-02, B7-S09: the emails the platform sends. Everything around the words comes from the look of the company — Amharic
|------------------------------------------------------------------------------
*/

return [
    'name' => [
        'reset' => 'የይለፍ ቃል መቀየሪያ',
        'invitation' => 'ግብዣ',
        'new_device' => 'አዲስ መሣሪያ ገብቷል',
        'staff_notice' => 'ለቡድንዎ የሚላክ ማሳወቂያ',
        'workspace_alert' => 'ለአስተዳዳሪዎች የሚላክ ማስጠንቀቂያ',
        'scheduled_report' => 'የተያዘለት ሪፖርት',
        'ticket_resolved' => 'የተፈታ ትኬትና ግምገማ',
        'transcript' => 'የውይይት ቅጂ',
    ],
    'subject' => [
        'reset' => 'የ:product የይለፍ ቃልዎን ይቀይሩ',
        'invitation' => 'ወደ :product ተጋብዘዋል',
        'new_device' => 'ወደ :product ካላወቅነው መሣሪያ አዲስ መግቢያ',
        'staff_notice' => ':title',
        'workspace_alert' => ':product ትኩረትዎን ይፈልጋል፦ :title',
        'scheduled_report' => ':report፣ :period',
        'ticket_resolved' => 'ጥያቄዎ :ticket ተፈትቷል',
        'transcript' => 'ከ:product ጋር ያደረጉት ውይይት',
    ],
    'title' => [
        'reset' => 'የይለፍ ቃልዎን ይቀይሩ',
        'invitation' => 'እንኳን ወደ :product በደህና መጡ',
        'new_device' => 'ካላወቅነው መሣሪያ አዲስ መግቢያ',
        'staff_notice' => ':title',
        'workspace_alert' => ':title',
        'scheduled_report' => ':report',
        'ticket_resolved' => 'ጥያቄዎ ተፈትቷል',
        'transcript' => 'የውይይትዎ ቅጂ',
    ],
    'body' => [
        'reset' => [
            'lead' => 'ለዚህ ኢሜይል አድራሻ የይለፍ ቃል መቀየሪያ ተጠይቋል። እርስዎ ከሆኑ አሁን አዲስ የይለፍ ቃል ይምረጡ።',
            'valid' => 'አገናኙ አንድ ጊዜ ብቻ፣ ለ:minutes ደቂቃዎች ይሠራል። አዲስ የይለፍ ቃል ሲያስገቡ ከሌሎች መሣሪያዎች ሁሉ ይወጣሉ።',
            'ignore' => 'ይህን ካልጠየቁ ኢሜይሉን ችላ ይበሉት። ምንም አልተቀየረም፤ የይለፍ ቃልም አልተቀየረም።',
        ],
        'invitation' => [
            'lead' => 'አንድ አስተዳዳሪ በ:product ላይ መለያ ከፍቶልዎታል። የይለፍ ቃል ያስገቡና ወዲያውኑ መጀመር ይችላሉ።',
            'valid' => 'ይህ አገናኝ አንድ ጊዜ ብቻ፣ ለ:days ቀናት ይሠራል። የይለፍ ቃልዎን ማንም አይመርጥልዎትም፣ ማንም አያየውም፤ በሚቀጥለው ገጽ እርስዎ ራስዎ ያስገቡታል።',
            'ignore' => 'ይህን አልጠበቁትም? ችላ ሊሉት ይችላሉ፤ ለአይቲ ኃላፊዎም ይንገሩ።',
        ],
        'new_device' => [
            'lead' => 'ወደ :product የገቡበት መሣሪያ ከዚህ በፊት አይተነው አናውቅም። እርስዎ ከሆኑ ምንም ማድረግ አያስፈልግም።',
            'not_you' => 'እርስዎ ካልሆኑ፣ አሁኑኑ የይለፍ ቃልዎን ይቀይሩ እና ለተቆጣጣሪዎ ያሳውቁ።',
            'manage' => 'የገቡባቸውን መሣሪያዎች በሙሉ በመለያዎ፣ በደኅንነት ክፍል ውስጥ ማየትና ማስወጣት ይችላሉ።',
        ],
        'staff_notice' => [
            'lead' => ':text',
            'why' => 'ይህ የደረሰዎት በማሳወቂያ ቅንብርዎ ምክንያት ነው። በመለያዎ ውስጥ መቀየር ይችላሉ።',
        ],
        'workspace_alert' => [
            'lead' => ':text',
            'why' => 'ይህ የደረሰዎት የ:product ኃላፊ ስለሆኑ ነው።',
        ],
        'scheduled_report' => [
            'lead' => 'ለ:period የተያዘው “:report” ሪፖርት ዝግጁ ነው።',
            'valid' => 'ይህን ሪፖርት የማየት ፈቃድ ያላቸው ሰዎች ብቻ አገናኙን መክፈት ይችላሉ።',
        ],
        'ticket_resolved' => [
            'lead' => 'ጥያቄዎ :ticket ተፈትቷል። ገና ያልተፈታ ነገር ካለ እንደገና ይጻፉልን።',
            'rate' => 'አገልግሎታችን እንዴት ነበር? በአንድ ጠቅታ ይንገሩን።',
        ],
        'transcript' => [
            'lead' => 'የጠየቁት ውይይት ይኸውልዎ።',
            'ignore' => 'ይህን ካልጠየቁ አንድ ሰው በስህተት የእርስዎን አድራሻ ጽፏል። ችላ ሊሉት ይችላሉ።',
        ],
    ],
    'action' => [
        'reset' => 'አዲስ የይለፍ ቃል ይምረጡ',
        'invitation' => 'የይለፍ ቃልዎን ያስገቡ',
        'new_device' => 'የይለፍ ቃሌን ይቀይሩ',
        'staff_notice' => 'ክፈት',
        'workspace_alert' => 'ተመልከት',
        'scheduled_report' => 'ሪፖርቱን ክፈት',
        'ticket_resolved' => 'ግምገማ ይስጡ',
    ],
    'fact' => [
        'device' => 'መሣሪያ',
        'place' => 'ቦታ',
        'time' => 'ሰዓት',
        'ip' => 'የአይ ፒ አድራሻ',
    ],
    'link_fallback' => 'ወይም ይህን ወደ አሳሽዎ ይለጥፉ፦',
    'sample' => [
        'title' => 'አንድ ትኬት ተመድቦልዎታል',
        'text' => '#4812፣ ያልደረሰ ገንዘብ፣ አሁን የእርስዎ ነው።',
        'report' => 'ሳምንታዊ ማጠቃለያ',
        'period' => 'ከታኅሣሥ 28 እስከ ጥር 3',
        'device' => 'Chrome በWindows ላይ',
        'place' => 'አዲስ አበባ፣ ኢትዮጵያ',
        'time' => 'ጥር 3፣ 07:04',
        'said_customer' => 'ብር 2,500 ለማውጣት ሞክሬ ነበር ግን እስካሁን አልደረሰኝም።',
        'said_team' => 'አመሰግናለሁ። ጥያቄውን አይቻለሁ፤ አሁኑኑ ላረጋግጥልዎ።',
    ],
];
