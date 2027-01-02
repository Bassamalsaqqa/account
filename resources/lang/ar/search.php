<?php

declare(strict_types=1);

return [
    'title' => 'البحث العام',
    'open_search' => 'فتح البحث السريع',
    'close_search' => 'إغلاق البحث',
    'search_hint' => 'اسم، رقم فاتورة أو رمز صنف',
    'search_placeholder' => 'ابحث عن زبون، مورد، صنف، فاتورة، شيك...',
    'clear_search' => 'مسح البحث',
    'quick_search' => 'بحث سريع',
    'shortcut' => 'Ctrl + K',
    'type_to_search' => 'اكتب حرفين على الأقل لبدء البحث...',
    'no_results' => 'لا توجد نتائج مطابقة',
    'no_results_desc' => 'جرّب كتابة اسم مختلف، أو رمز SKU، أو رقم المستند.',
    'loading' => 'جاري البحث...',
    'slow_loading' => 'البحث يستغرق وقتاً أطول من المعتاد...',
    'offline_notice' => 'أنت غير متصل بالإنترنت حالياً.',
    'error_occurred' => 'تعذر إتمام البحث، يرجى المحاولة لاحقاً.',
    'retry' => 'إعادة المحاولة',
    'results_count' => '{0} لا توجد نتائج|{1} تم العثور على نتيجة واحدة|[2] تم العثور على نتيجتين|[3,10] تم العثور على :count نتائج|[11,*] تم العثور على :count نتيجة',
    'load_more' => 'تحميل المزيد من النتائج',

    // Categories
    'categories' => [
        'customer' => 'الزبائن',
        'vendor' => 'الموردون',
        'product' => 'الأصناف',
        'invoice' => 'فواتير المبيعات',
        'quotation' => 'عروض الأسعار',
        'purchase' => 'فواتير المشتريات',
        'check' => 'الشيكات',
    ],

    // Check Directions
    'direction_incoming' => 'شيك وارد',
    'direction_outgoing' => 'شيك صادر',

    // Statuses
    'statuses' => [
        'active' => 'نشط',
        'inactive' => 'غير نشط',
        'draft' => 'مسودة',
        'sent' => 'مرسل',
        'posted' => 'مرحل',
        'void' => 'ملغي',
        'cancelled' => 'ملغي',
        'received' => 'مستلم',
        'deposited' => 'مودع',
        'issued' => 'صادر',
        'cleared' => 'محصل',
        'returned' => 'مرتجع',
        'accepted' => 'مقبول',
        'rejected' => 'مرفوض',
        'expired' => 'منتهي الصلاحية',
    ],

    // Hints
    'hints' => [
        'navigate' => 'للتنقل',
        'select' => 'للاختيار',
        'close' => 'للإغلاق',
    ],
];
