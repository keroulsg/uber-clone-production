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
];
