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
        'outcome_unknown' => 'Apaczka nie odpowiedziała na zlecenie przesyłki :shipment, więc zlecenie może istnieć. Nic nie zostanie wysłane ponownie: sprawdź panel Apaczki, a potem rozstrzygnij przesyłkę na stronie Przesyłki Apaczki („Przejmij zlecenie Apaczki” albo „Potwierdzam: niewysłane”) lub poleceniem apaczka:resolve-send :shipment z --order-id albo --not-sent.',
        'not_unknown' => 'Ta przesyłka nie czeka na decyzję w sprawie zlecenia Apaczki bez odpowiedzi.',
        'invalid_order_id' => 'Numer zlecenia Apaczki składa się z cyfr.',
        'reference_mismatch' => 'Zlecenie Apaczki :id nie ma numeru referencyjnego tej przesyłki, więc nie jest jej zleceniem.',
        'adopt_cancelled' => 'Zlecenie Apaczki :id jest anulowane.',
        'confirmed_not_sent' => 'Apaczka nie utworzyła tego zlecenia (potwierdzone przez właściciela). Można je wysłać ponownie.',
        'order_known' => 'Apaczka utworzyła zlecenie :id dla tej przesyłki, więc nie jest ona niewysłana: przejmij je („Przejmij zlecenie Apaczki” na stronie Przesyłki Apaczki albo apaczka:resolve-send bez opcji).',
    ],
    'resolve' => [
        'one_option' => 'Podaj tylko jedną z opcji --order-id lub --not-sent.',
        'missing_option' => 'Ta przesyłka nie ma zapisanego numeru zlecenia Apaczki: podaj --order-id ze zleceniem znalezionym w panelu Apaczki albo --not-sent, jeśli Apaczka nie ma dla niej zlecenia.',
        'not_found' => 'Nie ma przesyłki Apaczki o tym numerze.',
        'adopted' => 'Przesyłka :shipment ma teraz zlecenie Apaczki :order.',
        'not_sent' => 'Przesyłka :shipment jest oznaczona jako niewysłana; jej linia jest znowu wolna.',
        'unexpected' => 'Nie udało się rozstrzygnąć przesyłki; szczegóły są w logu.',
    ],
    'page' => [
        'navigation_label' => 'Przesyłki Apaczki',
        'title' => 'Przesyłki Apaczki',
        'subheading' => 'Wychodzące paczki Apaczki. Zaznacz paczki przekazywane kurierowi, aby wydrukować protokół przekazania, albo rozstrzygnij wysyłkę, na którą Apaczka nie odpowiedziała.',
        'columns' => [
            'order' => 'Zamówienie',
            'reference' => 'Numer referencyjny',
            'external_id' => 'Zlecenie Apaczki',
            'tracking_number' => 'List przewozowy',
            'status' => 'Status',
            'error' => 'Komunikat',
            'created_at' => 'Utworzono',
        ],
    ],
    'handover' => [
        'action' => 'Protokół przekazania',
        'failed' => 'Nie udało się wydrukować protokołu przekazania',
        'none' => 'Żadna z zaznaczonych przesyłek nie ma zlecenia Apaczki, które można przekazać.',
        'too_many' => 'Zaznacz najwyżej :max przesyłek na jeden protokół przekazania.',
        'forbidden' => 'Nie możesz drukować protokołu przekazania dla jednej z zaznaczonych przesyłek.',
        'unexpected' => 'Coś poszło nie tak; szczegóły są w logu.',
    ],
    'recovery' => [
        'adopt' => 'Przejmij zlecenie Apaczki',
        'adopt_description' => 'Znajdź w panelu Apaczki zlecenie z numerem referencyjnym :reference i wpisz jego numer. Nic nie zostanie wysłane do Apaczki.',
        'adopt_recorded' => 'Apaczka odpowiedziała na wysyłkę tej przesyłki zleceniem :id, więc jest ono wpisane.',
        'order_id' => 'Numer zlecenia Apaczki',
        'adopted' => 'Przesyłka ma teraz zlecenie Apaczki :order.',
        'confirm_not_sent' => 'Potwierdzam: niewysłane',
        'confirm_heading' => 'Apaczka nie ma zlecenia dla tej przesyłki?',
        'confirm_unanswered' => 'Apaczka nie odpowiedziała na wysyłkę tej przesyłki (:time), więc zlecenie może istnieć. Najpierw wyszukaj w panelu Apaczki numer referencyjny :reference, a jeśli zlecenie tam jest, użyj „Przejmij zlecenie Apaczki”. Potwierdzenie zwalnia linię: następne Utwórz lub Ponów wyśle nowe zlecenie, a jeśli Apaczka ma to zlecenie, paczka zostanie wysłana dwa razy.',
        'confirm_interrupted' => 'Uwaga: wysyłka tej przesyłki zaczęła się :time i nigdy się nie skończyła, bo proces zatrzymał się w trakcie wywołania Apaczki. Apaczka mogła już utworzyć zlecenie. Zanim potwierdzisz, wyszukaj w panelu Apaczki numer referencyjny :reference, a jeśli zlecenie tam jest, użyj „Przejmij zlecenie Apaczki”. Potwierdzenie zwalnia linię: następne Utwórz lub Ponów wyśle nowe zlecenie, a jeśli Apaczka ma to zlecenie, paczka zostanie wysłana dwa razy.',
        'not_sent' => 'Przesyłka jest oznaczona jako niewysłana; jej linia jest znowu wolna.',
        'failed' => 'Nie udało się rozstrzygnąć przesyłki',
        'unexpected' => 'Coś poszło nie tak; szczegóły są w logu.',
    ],
];
