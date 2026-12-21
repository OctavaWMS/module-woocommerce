<?php

declare(strict_types=1);

/**
 * Изпрати.БГ — Bulgarian UI overrides (keys = canonical English msgids from __('…', 'izprati-bulgaria-shipping')).
 *
 * Add rows here as you introduce new tenant-facing strings. Default Octava installs
 * skip this file ({@see BrandedStrings}).
 */

return [
    // Integration identity
    'OctavaWMS' => 'Изпрати.БГ',
    'OctavaWMS Connector' => 'Изпрати.БГ',
    'Shipment' => 'Пратка',
    'Shipping labels and parcel boxes' => 'Товарителница и кутии за пратки',
    'Create shipping label' => 'Създай товарителница',

    // Settings page — connection area
    'Shipping is connected. Account approval is pending.' =>
        'Доставките са свързани. Очаква се потвърждение на профила.',
    'Your Izprati account is linked. You can continue setting up shipping below.' =>
        'Профилът Ви в Изпрати.БГ е свързан. Продължете с настройките за доставка по-долу.',
    'Shipping is connected. Account approval expired. Select Reconnect shipping to start a new approval.' =>
        'Доставките са свързани. Срокът за потвърждение на профила изтече. Изберете „Повторно свързване на доставките“.',
    'Check account approval' => 'Проверете потвърждението на профила',
    'Continue account approval' => 'Продължете с потвърждението на профила',
    'When prompted, sign in or create an Izprati account and approve this store. You will return here to finish setup.' =>
        'Влезте или създайте профил в Изпрати.БГ и потвърдете свързването на магазина. След това ще се върнете тук, за да завършите настройките.',
    'Open Izprati account' => 'Отворете профила си в Изпрати.БГ',
    'Reconnect shipping' => 'Повторно свързване на доставките',
    'Open shipping panel' => 'Отворете панела за доставки',
    'Connecting shipping reports the store name, URL, software versions, language, country, currency, connection status and last activity to AccountPortal and notifies our team. This report does not link an account or start a subscription.' =>
        'При свързване на доставките изпращаме до AccountPortal името и адреса на магазина, версиите на софтуера, езика, държавата, валутата, състоянието на връзката и последната активност. Екипът ни получава известие. С този отчет не се свързва профил и не се активира абонамент.',
    'Privacy policy' => 'Политика за поверителност',
    'Connected to OctavaWMS' => 'Свързано с Изпрати.БГ',
    'Connect to OctavaWMS' => 'Свързване с Изпрати.БГ',
    'Connect your store to OctavaWMS for shipping label generation and order management.' =>
        'Свържете магазина с Изпрати.БГ за генериране на товарителници и управление на поръчки.',
    'Send new orders to OctavaWMS automatically' => 'Изпращай нови поръчки към Изпрати.БГ автоматично',

    // Settings page — carrier matrix
    'Carrier meta mapping (Woo → Octava)' => 'Carrier meta mapping (Woo → Изпрати.БГ)',
    'Map WooCommerce order meta (e.g. courierName, courierID) and optional delivery_type to a carrier service, rate, and pickup strategy. Saved to your OctavaWMS integration source (same as Orderadmin settings).' =>
        'Свържете мета данни на поръчката (напр. courierName, courierID) и delivery_type с услуга, тарифа и стратегия за получаване. Записва се в интеграционния Ви акаунт в Изпрати.БГ.',

    // Connection / auth error messages
    'Connect request failed. Check your site can reach the OctavaWMS service.' =>
        'Заявката за свързване не успя. Проверете дали сайтът достига услугата Изпрати.БГ.',

    // Order panel / label meta-box
    'Could not load OctavaWMS status.' => 'Неуспешно зареждане на статус от Изпрати.БГ.',
    'Could not open Octava panel.' => 'Панелът на Изпрати.БГ не може да се отвори.',
    'Could not open Octava panel. Try connecting again or check logs.' =>
        'Панелът на Изпрати.БГ не може да се отвори. Опитайте отново да се свържете или проверете логовете.',
    'OctavaWMS Connector: no API key stored yet. One will be requested automatically on the first order action, or you can connect manually on the Integrations tab.' =>
        'Изпрати.БГ: няма записан API ключ. Ще се поиска автоматично при първо действие с поръчка или можете да се свържете ръчно от раздел Интеграции.',
    'OctavaWMS could not generate a shipping label. See order notes.' =>
        'Изпрати.БГ не успя да генерира товарителница. Вижте бележките към поръчката.',
    'OctavaWMS could not process this shipment. See the message below or open the delivery request in OctavaWMS.' =>
        'Изпрати.БГ не успя да обработи тази пратка. Вижте съобщението по-долу или отворете заявката за доставка в Изпрати.БГ.',
    'OctavaWMS label generation failed: %s' => 'Неуспешно генериране на товарителница в Изпрати.БГ: %s',
    'Order is in OctavaWMS; waiting for a shipment (delivery request) to appear.' =>
        'Поръчката е в Изпрати.БГ; очаква се пратка (заявка за доставка).',
    'This order is not in OctavaWMS yet. Upload it to create shipments and labels.' =>
        'Поръчката все още не е в Изпрати.БГ. Качете я за създаване на пратки и товарителници.',
    'Re-import order' => 'Импортирай поръчката отново',
    'Re-importing…' => 'Повторно импортиране…',
    'COD mismatch: WooCommerce %1$s; OctavaWMS %2$s.' =>
        'Разлика в наложения платеж: WooCommerce %1$s; Изпрати.БГ %2$s.',
    'Re-import the order to update OctavaWMS. Existing carrier labels are not changed.' =>
        'Импортирайте поръчката отново, за да обновите Изпрати.БГ. Съществуващите товарителници няма да бъдат променени.',

    'Multiple shipments. Check the COD for each shipment in OctavaWMS before creating labels.' =>
        'Има няколко пратки. Проверете наложения платеж на всяка в Изпрати.БГ преди издаване на товарителници.',
    'COD cannot be verified. Check the shipment amount, payment status and currency before creating a label.' =>
        'Наложеният платеж не може да бъде потвърден. Проверете сумата, статуса на плащане и валутата преди издаване на товарителница.',
    'The carrier may collect %1$s instead of the override %2$s. Verify the shipment before creating a label.' =>
        'Куриерът може да събере %1$s вместо зададената сума %2$s. Проверете пратката преди издаване на товарителница.',
    'Check the existing label with the carrier. Re-importing cannot change it.' =>
        'Проверете съществуващата товарителница при куриера. Повторният импорт не може да я промени.',

    // Checkout delivery method
    'Calculated carrier delivery rates from OctavaWMS.' =>
        'Изчислени тарифи за доставка от Изпрати.БГ.',
    'Choose a pickup point before placing the order.' =>
        'Изберете пункт за получаване преди завършване на поръчката.',

    // Native WooCommerce bulk actions
    'Create labels' => 'Създай товарителници',
    'Print labels' => 'Принтирай товарителници',
    'Create and print labels' => 'Създай и принтирай товарителници',
];
