<?php

// Arabic labels for values the apps read from the database. The values themselves stay
// English in the database; the API returns these next to them as *_ar fields, and a client
// that has no Arabic shows the original value.
return [
    // vehicle_types.name in the database
    'vehicle_classes' => [
        'Economy' => 'اقتصادي',
        'Comfort' => 'مريح',
        'Premium' => 'بريميوم',
        'Motorcycle' => 'موتوسكيل',
        'Van' => 'فان',
        'Bus' => 'أتوبيس',
    ],

    // service_areas.name in the database, when the city is not in intercity_destinations
    'areas' => [
        'Cairo' => 'القاهرة',
        'Giza' => 'الجيزة',
        'Alexandria' => 'الإسكندرية',
        'Zamalek' => 'الزمالك',
        'Dokki' => 'الدقي',
        'Downtown Cairo' => 'وسط البلد',
        'New Cairo' => 'القاهرة الجديدة',
        '6th of October' => '٦ أكتوبر',
        'Sheikh Zayed' => 'الشيخ زايد',
        'Maadi' => 'المعادي',
        'Nasr City' => 'مدينة نصر',
        'Heliopolis' => 'مصر الجديدة',
    ],

    // feature_flags.code -> the Arabic name and description the admin screen shows
    'features' => [
        'scheduled_rides' => ['name' => 'رحلات مجدولة', 'description' => 'جدولة الرحلة مقدمًا'],
        'multi_stop_rides' => ['name' => 'رحلات بأكثر من محطة', 'description' => 'رحلة بأكثر من وجهة'],
        'driver_destination_mode' => ['name' => 'وضع وجهة الكابتن', 'description' => 'الكابتن يحدد وجهته عشان تجيله رحلات على طريقه'],
        'corporate_accounts' => ['name' => 'حسابات الشركات', 'description' => 'فواتير الشركات وإدارة الحسابات'],
        'cash_payments' => ['name' => 'الدفع كاش', 'description' => 'اسمح للركاب بالدفع كاش'],
        'wallet_payments' => ['name' => 'الدفع بالمحفظة', 'description' => 'اسمح للركاب بالدفع من المحفظة'],
        'driver_wallet' => ['name' => 'محفظة الكابتن', 'description' => 'رصيد محفظة الكابتن ومتابعة أرباحه'],
        'driver_settlements' => ['name' => 'تسويات الكباتن', 'description' => 'طلبات تسوية الكابتن وموافقة الأدمن'],
        'ratings' => ['name' => 'التقييمات', 'description' => 'تقييم الراكب والكابتن بعد الرحلة'],
        'promotions' => ['name' => 'العروض', 'description' => 'حملات وعروض ترويجية'],
        'promo_codes' => ['name' => 'كودات الخصم', 'description' => 'كودات خصم للركاب'],
        'referral_program' => ['name' => 'برنامج الترشيح', 'description' => 'مكافآت ترشيح الركاب'],
        'loyalty_program' => ['name' => 'برنامج الولاء', 'description' => 'مكافآت ولاء بالنقاط'],
        'cashback_program' => ['name' => 'الكاش باك', 'description' => 'كاش باك على الرحلات'],
        'driver_mobile_app' => ['name' => 'تطبيق الكابتن', 'description' => 'دعم تطبيق الكابتن على الموبايل'],
        'rider_mobile_app' => ['name' => 'تطبيق الراكب', 'description' => 'دعم تطبيق الراكب على الموبايل'],
        'push_notifications' => ['name' => 'الإشعارات الفورية', 'description' => 'إرسال إشعارات فورية للموبايل'],
        'service_areas' => ['name' => 'مناطق الخدمة', 'description' => 'حدود مناطق الخدمة الجغرافية'],
        'city_zones' => ['name' => 'مناطق المدينة', 'description' => 'إدارة المناطق جوه المدينة'],
        'airport_zones' => ['name' => 'مناطق المطار', 'description' => 'مناطق وأسعار خاصة بالمطار'],
        'dynamic_pricing' => ['name' => 'التسعير الديناميكي', 'description' => 'تعديل الأجرة حسب الوقت'],
        'surge_pricing' => ['name' => 'تسعير الذروة', 'description' => 'مضاعف السعر وقت الطلب العالي'],
        'peak_pricing' => ['name' => 'تسعير ساعات الذروة', 'description' => 'تعديل الأجرة في ساعات الذروة'],
        'night_pricing' => ['name' => 'تسعير الليل', 'description' => 'زيادة على أجرة الليل'],
        'instapay_gateway' => ['name' => 'بوابة إنستا باي', 'description' => 'ربط الدفع بإنستا باي'],
        'vodafone_cash_gateway' => ['name' => 'بوابة فودافون كاش', 'description' => 'ربط الدفع بفودافون كاش'],
        'paymob_gateway' => ['name' => 'بوابة باي موب', 'description' => 'ربط الدفع بباي موب'],
        'fawry_gateway' => ['name' => 'بوابة فوري', 'description' => 'ربط الدفع بفوري'],
        'card_gateway' => ['name' => 'بوابة الكروت', 'description' => 'ربط الدفع بالكروت (ائتمان/خصم)'],
        'vip_system' => ['name' => 'نظام VIP', 'description' => 'نظام مستويات VIP للركاب والكباتن'],
        'vip_priority_matching' => ['name' => 'أولوية VIP في التوصيل', 'description' => 'ركاب VIP بيجيلهم كابتن أول'],
        'vip_discount' => ['name' => 'خصم VIP', 'description' => 'نسب خصم لأعضاء مستوى VIP'],
        'vip_airport_service' => ['name' => 'خدمة مطار VIP', 'description' => 'توصيل مخصص للمطار لأعضاء VIP'],
        'vip_support' => ['name' => 'دعم VIP', 'description' => 'دعم بأولوية لأعضاء VIP'],
        'ride_requests' => ['name' => 'طلبات الرحلات', 'description' => 'اسمح للركاب بإنشاء طلبات رحلات جديدة'],
        'ride_acceptance' => ['name' => 'قبول الرحلات', 'description' => 'اسمح للكباتن بقبول طلبات الرحلات'],
        'ride_arrival' => ['name' => 'وصول الكابتن', 'description' => 'اسمح للكباتن بتأكيد الوصول لنقطة التحميل'],
        'ride_start' => ['name' => 'بدء الرحلة', 'description' => 'اسمح للكباتن ببدء الرحلات'],
        'ride_completion' => ['name' => 'إنهاء الرحلة', 'description' => 'اسمح للكباتن بإنهاء الرحلات'],
        'support_tickets' => ['name' => 'تذاكر الدعم', 'description' => 'نظام تذاكر دعم للركاب والكباتن'],
        'notifications' => ['name' => 'الإشعارات', 'description' => 'نظام إشعارات جوه التطبيق'],
        'female_driver_only' => ['name' => 'كابتن ست بس', 'description' => 'اسمح للراكب بطلب كابتن ست بس'],
        'trusted_contacts' => ['name' => 'جهات موثوقة', 'description' => 'شارك حالة الرحلة مع جهات موثوقة'],
        'emergency_button' => ['name' => 'زرار الطوارئ', 'description' => 'زرار تنبيه طوارئ جوه التطبيق'],
        'ride_sharing_code' => ['name' => 'كود مشاركة الرحلة', 'description' => 'شارك كود الرحلة للمتابعة'],
    ],

    'feature_categories' => [
        'Advanced Features' => 'خصائص متقدمة',
        'Finance Features' => 'خصائص مالية',
        'Marketing Features' => 'خصائص تسويقية',
        'Mobile Features' => 'خصائص الموبايل',
        'Operations Features' => 'خصائص التشغيل',
        'Payment Features' => 'خصائص الدفع',
        'Premium Features' => 'خصائص مميزة',
        'Ride Features' => 'خصائص الرحلات',
        'Safety Features' => 'خصائص الأمان',
    ],

    // ledger_accounts.type and the code prefix in the trial balance
    'ledger_types' => [
        'asset' => 'أصول',
        'liability' => 'التزامات',
        'revenue' => 'إيراد',
        'equity' => 'حقوق ملكية',
        'expense' => 'مصروف',
    ],

    'ledger_accounts' => [
        'cash_held_by_driver' => 'كاش مع الكابتن',
        'driver_earnings' => 'أرباح الكابتن',
        'platform_cancellation_pool' => 'حصيلة إلغاءات المنصة',
        'platform_commission' => 'عمولة المنصة',
        'rider_receivable' => 'مستحق على الراكب',
        'rider_credit' => 'رصيد الراكب',
        'driver_receivable' => 'مستحق على الكابتن',
        'cash' => 'الكاش',
        'revenue' => 'الإيراد',
    ],

    // The exact text stored in rider_penalties.reason. The stored text is never changed;
    // the API returns this Arabic label next to it.
    'cancellation_reasons' => [
        'Late cancellation after the captain waited at the pickup' => 'إلغاء متأخر بعد ما الكابتن استنى عند نقطة التحميل',
        'Late cancellation, captain at pickup' => 'إلغاء متأخر والكابتن عند نقطة التحميل',
        'Late cancellation' => 'إلغاء متأخر',
        'Rider did not show up' => 'الراكب مجاش',
    ],
];
