<?php

namespace App\Support;

/**
 * The self-order menu in the languages of Makkah's visitors (Hajj and Umrah). The interface is
 * translated here; product and category names show in English (the owner's English name) when
 * one is set, otherwise in Arabic, with photos and prices for everyone.
 */
final class SelfOrderI18n
{
    public const LANGS = [
        'ar' => ['name' => 'العربية', 'dir' => 'rtl'],
        'en' => ['name' => 'English', 'dir' => 'ltr'],
        'ur' => ['name' => 'اردو', 'dir' => 'rtl'],
        'id' => ['name' => 'Bahasa Indonesia', 'dir' => 'ltr'],
        'ms' => ['name' => 'Bahasa Melayu', 'dir' => 'ltr'],
        'tr' => ['name' => 'Türkçe', 'dir' => 'ltr'],
        'bn' => ['name' => 'বাংলা', 'dir' => 'ltr'],
        'fr' => ['name' => 'Français', 'dir' => 'ltr'],
        'fa' => ['name' => 'فارسی', 'dir' => 'rtl'],
    ];

    private const T = [
        'tagline' => ['ar' => 'اطلب بنفسك · ادفع عند الكاشير', 'en' => 'Order yourself · Pay at the counter', 'ur' => 'خود آرڈر کریں · کاؤنٹر پر ادائیگی کریں',
            'id' => 'Pesan sendiri · Bayar di kasir', 'ms' => 'Pesan sendiri · Bayar di kaunter', 'tr' => 'Kendin sipariş ver · Kasada öde',
            'bn' => 'নিজেই অর্ডার করুন · কাউন্টারে পরিশোধ করুন', 'fr' => 'Commandez vous-même · Payez à la caisse', 'fa' => 'خودتان سفارش دهید · پرداخت در صندوق'],
        'sar' => ['ar' => 'ر.س', 'en' => 'SAR', 'ur' => 'ریال', 'id' => 'SAR', 'ms' => 'SAR', 'tr' => 'SAR', 'bn' => 'রিয়াল', 'fr' => 'SAR', 'fa' => 'ریال'],
        'kcal' => ['ar' => 'سعرة', 'en' => 'kcal', 'ur' => 'کیلوری', 'id' => 'kkal', 'ms' => 'kkal', 'tr' => 'kcal', 'bn' => 'ক্যালরি', 'fr' => 'kcal', 'fa' => 'کالری'],
        'empty' => ['ar' => 'المنيو فاضي الحين، اطلب من الكاشير مباشرة.', 'en' => 'The menu is empty now, please order at the counter.',
            'ur' => 'مینو ابھی خالی ہے، براہ کرم کاؤنٹر پر آرڈر کریں۔', 'id' => 'Menu sedang kosong, silakan pesan di kasir.', 'ms' => 'Menu kosong buat masa ini, sila pesan di kaunter.',
            'tr' => 'Menü şu an boş, lütfen kasadan sipariş verin.', 'bn' => 'মেনু এখন খালি, কাউন্টারে অর্ডার করুন।', 'fr' => 'Le menu est vide, commandez à la caisse.', 'fa' => 'منو فعلاً خالی است، لطفاً از صندوق سفارش دهید.'],
        'total' => ['ar' => 'المجموع', 'en' => 'Total', 'ur' => 'کل', 'id' => 'Total', 'ms' => 'Jumlah', 'tr' => 'Toplam', 'bn' => 'মোট', 'fr' => 'Total', 'fa' => 'جمع'],
        'review' => ['ar' => 'راجع وأرسل', 'en' => 'Review & send', 'ur' => 'دیکھیں اور بھیجیں', 'id' => 'Periksa & kirim', 'ms' => 'Semak & hantar',
            'tr' => 'Kontrol et ve gönder', 'bn' => 'দেখে পাঠান', 'fr' => 'Vérifier et envoyer', 'fa' => 'بررسی و ارسال'],
        'your_order' => ['ar' => 'طلبك', 'en' => 'Your order', 'ur' => 'آپ کا آرڈر', 'id' => 'Pesanan Anda', 'ms' => 'Pesanan anda', 'tr' => 'Siparişiniz',
            'bn' => 'আপনার অর্ডার', 'fr' => 'Votre commande', 'fa' => 'سفارش شما'],
        'name' => ['ar' => 'اسمك (عشان ننادي عليك)', 'en' => 'Your name (so we can call you)', 'ur' => 'آپ کا نام (پکارنے کے لیے)', 'id' => 'Nama Anda (untuk dipanggil)',
            'ms' => 'Nama anda (untuk dipanggil)', 'tr' => 'Adınız (çağırmamız için)', 'bn' => 'আপনার নাম (ডাকার জন্য)', 'fr' => 'Votre nom (pour vous appeler)', 'fa' => 'نام شما (برای صدا زدن)'],
        'phone' => ['ar' => 'جوالك (لنقاط الولاء)', 'en' => 'Mobile (for loyalty points)', 'ur' => 'موبائل (لائلٹی پوائنٹس کے لیے)', 'id' => 'Nomor HP (poin loyalitas)',
            'ms' => 'Telefon (mata kesetiaan)', 'tr' => 'Telefon (sadakat puanı)', 'bn' => 'মোবাইল (লয়্যালটি পয়েন্ট)', 'fr' => 'Mobile (points fidélité)', 'fa' => 'موبایل (امتیاز وفاداری)'],
        'consent' => ['ar' => 'لو كتبت جوالك: أوافق إن المحل يحفظه لنقاط الولاء ورسائل طلبي.', 'en' => 'If I enter my mobile: I agree the shop keeps it for loyalty points and order messages.',
            'ur' => 'اگر میں نمبر لکھوں: میں متفق ہوں کہ دکان اسے لائلٹی اور آرڈر پیغامات کے لیے محفوظ رکھے۔', 'id' => 'Jika saya isi nomor HP: saya setuju toko menyimpannya untuk poin dan pesan pesanan.',
            'ms' => 'Jika saya isi nombor: saya setuju kedai menyimpannya untuk mata dan mesej pesanan.', 'tr' => 'Numaramı yazarsam: mağazanın sadakat ve sipariş mesajları için saklamasını kabul ediyorum.',
            'bn' => 'নম্বর দিলে: দোকান এটি লয়্যালটি ও অর্ডার বার্তার জন্য রাখবে, আমি সম্মত।', 'fr' => 'Si je donne mon mobile : j\'accepte que la boutique le garde pour la fidélité et les messages de commande.',
            'fa' => 'اگر شماره بدهم: موافقم فروشگاه آن را برای امتیاز و پیام‌های سفارش نگه دارد.'],
        'note' => ['ar' => 'ملاحظة على الطلب', 'en' => 'Note for the order', 'ur' => 'آرڈر کے لیے نوٹ', 'id' => 'Catatan pesanan', 'ms' => 'Nota pesanan',
            'tr' => 'Sipariş notu', 'bn' => 'অর্ডারের নোট', 'fr' => 'Remarque', 'fa' => 'یادداشت سفارش'],
        'optional' => ['ar' => 'اختياري', 'en' => 'Optional', 'ur' => 'اختیاری', 'id' => 'Opsional', 'ms' => 'Pilihan', 'tr' => 'İsteğe bağlı', 'bn' => 'ঐচ্ছিক', 'fr' => 'Facultatif', 'fa' => 'اختیاری'],
        'send' => ['ar' => 'أرسل الطلب للكاشير', 'en' => 'Send the order to the counter', 'ur' => 'آرڈر کاؤنٹر کو بھیجیں', 'id' => 'Kirim pesanan ke kasir',
            'ms' => 'Hantar pesanan ke kaunter', 'tr' => 'Siparişi kasaya gönder', 'bn' => 'অর্ডার কাউন্টারে পাঠান', 'fr' => 'Envoyer à la caisse', 'fa' => 'ارسال سفارش به صندوق'],
        'hint' => ['ar' => 'الدفع عند الكاشير. بعد الإرسال يطلع لك رقم طلبك.', 'en' => 'Pay at the counter. You get your order number after sending.',
            'ur' => 'ادائیگی کاؤنٹر پر۔ بھیجنے کے بعد آپ کو آرڈر نمبر ملے گا۔', 'id' => 'Bayar di kasir. Nomor pesanan muncul setelah dikirim.', 'ms' => 'Bayar di kaunter. Nombor pesanan keluar selepas dihantar.',
            'tr' => 'Ödeme kasada. Gönderince sipariş numaranız çıkar.', 'bn' => 'কাউন্টারে পরিশোধ। পাঠানোর পর অর্ডার নম্বর পাবেন।', 'fr' => 'Paiement à la caisse. Votre numéro s\'affiche après l\'envoi.',
            'fa' => 'پرداخت در صندوق. بعد از ارسال شماره سفارش می‌آید.'],
        'add' => ['ar' => 'أضف +', 'en' => 'Add +', 'ur' => 'شامل +', 'id' => 'Tambah +', 'ms' => 'Tambah +', 'tr' => 'Ekle +', 'bn' => 'যোগ +', 'fr' => 'Ajouter +', 'fa' => 'افزودن +'],
        'added' => ['ar' => 'انضاف ', 'en' => 'Added ', 'ur' => 'شامل ہو گیا: ', 'id' => 'Ditambahkan: ', 'ms' => 'Ditambah: ', 'tr' => 'Eklendi: ', 'bn' => 'যোগ হয়েছে: ', 'fr' => 'Ajouté : ', 'fa' => 'اضافه شد: '],
        'busy' => ['ar' => 'محاولات كثيرة، انتظر دقيقة وحاول.', 'en' => 'Too many tries, wait a minute and try again.', 'ur' => 'بہت زیادہ کوششیں، ایک منٹ بعد کوشش کریں۔',
            'id' => 'Terlalu banyak percobaan, tunggu sebentar.', 'ms' => 'Terlalu banyak cubaan, tunggu sebentar.', 'tr' => 'Çok fazla deneme, bir dakika bekleyin.',
            'bn' => 'অনেকবার চেষ্টা, এক মিনিট পর আবার চেষ্টা করুন।', 'fr' => 'Trop d\'essais, attendez une minute.', 'fa' => 'تلاش زیاد، یک دقیقه صبر کنید.'],
        'offline' => ['ar' => 'تأكد من الإنترنت وحاول مرة ثانية.', 'en' => 'Check your internet and try again.', 'ur' => 'انٹرنیٹ چیک کریں اور دوبارہ کوشش کریں۔',
            'id' => 'Periksa internet dan coba lagi.', 'ms' => 'Semak internet dan cuba lagi.', 'tr' => 'İnterneti kontrol edip tekrar deneyin.',
            'bn' => 'ইন্টারনেট দেখে আবার চেষ্টা করুন।', 'fr' => 'Vérifiez internet et réessayez.', 'fa' => 'اینترنت را بررسی و دوباره تلاش کنید.'],
        'flip' => ['ar' => 'اضغط الصنف عشان ينقلب ويوريك التفاصيل', 'en' => 'Tap an item to flip it and see details', 'ur' => 'تفصیل دیکھنے کے لیے آئٹم دبائیں',
            'id' => 'Ketuk menu untuk melihat detail', 'ms' => 'Ketik menu untuk melihat butiran', 'tr' => 'Ayrıntı için ürüne dokunun',
            'bn' => 'বিস্তারিত দেখতে আইটেমে চাপুন', 'fr' => 'Touchez un plat pour voir les détails', 'fa' => 'برای جزئیات روی آیتم بزنید'],
        'lang' => ['ar' => 'اللغة', 'en' => 'Language', 'ur' => 'زبان', 'id' => 'Bahasa', 'ms' => 'Bahasa', 'tr' => 'Dil', 'bn' => 'ভাষা', 'fr' => 'Langue', 'fa' => 'زبان'],
    ];

    public static function lang(?string $asked): string
    {
        return isset(self::LANGS[$asked ?? '']) ? (string) $asked : 'ar';
    }

    /** @return array<string, string> */
    public static function strings(string $lang): array
    {
        return array_map(fn (array $t) => $t[$lang] ?? $t['en'] ?? $t['ar'], self::T);
    }
}
