<?php

declare(strict_types=1);

return [
    'content' => 'Zamówienie :reference',
    'templates' => [
        'products' => 'Według produktów zamówienia',
        'default' => 'Domyślna paczka (ustawienia)',
    ],
    'sending_methods' => [
        'self' => 'Nadanie w punkcie lub oddziale',
        'courier' => 'Odbiór przez kuriera :date, :from–:to',
    ],
    'errors' => [
        'receiver_incomplete' => 'Adres dostawy jest niepełny: Apaczka potrzebuje nazwy odbiorcy, ulicy, kodu pocztowego, miasta i kraju. Uzupełnij adres zamówienia i spróbuj ponownie.',
        'missing_point' => 'Ta usługa Apaczki dostarcza do punktu odbioru, a zamówienie nie ma wybranego punktu.',
        'sender_incomplete' => 'Adres nadawcy na stronie ustawień Apaczki jest niepełny.',
        'insurance_currency' => 'Apaczka ubezpiecza tylko w PLN, a to zamówienie jest w innej walucie.',
        'cod_bank_account' => 'Pobranie wymaga konta bankowego: wpisz konto do pobrań na stronie ustawień Apaczki.',
        'service_unavailable' => 'Apaczka nie oferuje tej usługi dla tej paczki.',
        'outcome_unknown' => 'Apaczka nie odpowiedziała na zlecenie przesyłki :shipment, więc zlecenie może istnieć. Nic nie zostanie wysłane ponownie: sprawdź panel Apaczki, a potem uruchom apaczka:resolve-send :shipment z --order-id albo --not-sent.',
        'not_unknown' => 'Ta przesyłka nie czeka na decyzję w sprawie zlecenia Apaczki bez odpowiedzi.',
        'invalid_order_id' => 'Numer zlecenia Apaczki składa się z cyfr.',
        'reference_mismatch' => 'Zlecenie Apaczki :id nie ma numeru referencyjnego tej przesyłki, więc nie jest jej zleceniem.',
        'adopt_cancelled' => 'Zlecenie Apaczki :id jest anulowane.',
        'confirmed_not_sent' => 'Apaczka nie utworzyła tego zlecenia (potwierdzone przez właściciela). Można je wysłać ponownie.',
        'order_known' => 'Apaczka utworzyła zlecenie :id dla tej przesyłki, więc nie jest ona niewysłana: przejmij je (apaczka:resolve-send bez opcji).',
    ],
    'resolve' => [
        'one_option' => 'Podaj dokładnie jedną z opcji --order-id lub --not-sent.',
        'not_found' => 'Nie ma przesyłki Apaczki o tym numerze.',
        'adopted' => 'Przesyłka :shipment ma teraz zlecenie Apaczki :order.',
        'not_sent' => 'Przesyłka :shipment jest oznaczona jako niewysłana; jej linia jest znowu wolna.',
        'unexpected' => 'Nie udało się rozstrzygnąć przesyłki; szczegóły są w logu.',
    ],
];
