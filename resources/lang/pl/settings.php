<?php

declare(strict_types=1);

return [
    'navigation_label' => 'Ustawienia Apaczka',
    'title' => 'Ustawienia Apaczka',
    'subheading' => 'Jak ten sklep wysyła paczki przez Apaczkę. Zapisywane są tylko wartości różniące się od domyślnych: pole puste lub równe wartości domyślnej podąża za wartością domyślną. Identyfikator i sekret aplikacji zostają w .env i nie są tu pokazywane.',
    'save' => 'Zapisz ustawienia',
    'saved' => 'Ustawienia Apaczka zapisane',

    'sections' => [
        'connection' => 'Połączenie',
        'sender' => 'Nadawca',
        'sending' => 'Nadanie i paczka',
        'cod' => 'Pobranie',
    ],

    'fields' => [
        'credentials' => 'Dane dostępowe do API',
        'environment' => 'Środowisko',
        'sender_name' => 'Nazwa firmy lub nadawcy',
        'sender_contact_person' => 'Osoba kontaktowa',
        'sender_street' => 'Ulica i numer',
        'sender_postal_code' => 'Kod pocztowy',
        'sender_city' => 'Miasto',
        'sender_country_code' => 'Kod kraju',
        'sender_phone' => 'Telefon',
        'sender_email' => 'E-mail',
        'pickup_type' => 'Domyślny odbiór',
        'label_format' => 'Format etykiety',
        'parcel_length_mm' => 'Domyślna długość paczki (mm)',
        'parcel_width_mm' => 'Domyślna szerokość paczki (mm)',
        'parcel_height_mm' => 'Domyślna wysokość paczki (mm)',
        'parcel_weight_g' => 'Domyślna waga paczki (g)',
        'cod_bankaccount_id' => 'Identyfikator konta bankowego w Apaczce',
        'cod_bankaccount' => 'Numer konta bankowego',
        'cod_max' => 'Najwyższa kwota pobrania: :service',
    ],

    'help' => [
        'credentials' => 'Ustaw APACZKA_APP_ID i APACZKA_APP_SECRET w pliku .env.',
        'sender' => 'Adres, z którego odbierane są paczki. Przed utworzeniem przesyłki wymagane są wszystkie pola poza osobą kontaktową.',
        'pickup_type' => 'Nadanie własne oznacza, że sam zawozisz paczkę do przewoźnika; kurier odbiera ją spod adresu.',
        'cod' => 'Konto bankowe, na które trafiają płatności za pobraniem. Identyfikator konta z Apaczki ma pierwszeństwo przed numerem konta.',
        'cod_bankaccount_id' => 'Identyfikator konta zapisanego w panelu Apaczki. Gdy jest ustawiony, numer konta poniżej jest pomijany.',
        'cod_bankaccount' => 'Używany tylko wtedy, gdy nie ustawiono identyfikatora konta z Apaczki.',
    ],

    'validation' => [
        'cod_bankaccount' => 'To nie jest poprawny numer konta: wpisz 26-cyfrowy numer rachunku (NRB) lub IBAN i sprawdź, czy nie ma literówki.',
    ],

    'hint' => [
        'default' => 'Domyślne',
        'stored' => 'Ustawione na tej stronie',
    ],

    'credentials' => [
        'set' => 'Ustawione',
        'not_set' => 'Nie ustawione',
    ],

    'environment' => [
        'sandbox' => 'Sandbox (testowe)',
        'production' => 'Produkcja',
    ],

    'pickup_types' => [
        'self' => 'Nadanie własne przez nadawcę',
        'courier' => 'Odbiór przez kuriera',
    ],

    'rows' => [
        'navigation_label' => 'Marża Apaczka',
        'title' => 'Marża Apaczka dla metody dostawy',
        'subheading' => 'Klient płaci aktualną cenę Apaczki plus procent, plus stała kwota raz na przesyłkę. Zero i zero zostawiają cenę Apaczki bez zmian.',
        'edit' => 'Edytuj marżę',
        'saved' => 'Marża zapisana',
        'columns' => [
            'name' => 'Metoda dostawy',
            'handler' => 'Obsługa',
            'markup_fixed' => 'Marża stała',
            'markup_percent' => 'Marża procentowa',
        ],
        'fields' => [
            'markup_fixed' => 'Marża stała',
            'markup_percent' => 'Marża procentowa',
        ],
        'help' => [
            'markup_fixed' => 'W głównej walucie sklepu, na przykład 4,50.',
            'markup_percent' => 'Od 0 do 999,99.',
        ],
        'validation' => [
            'markup_fixed' => 'Podaj nieujemną kwotę z najwyżej dwoma miejscami po przecinku, na przykład 1 234,50.',
            'markup_fixed_max' => 'Kwota jest zbyt wysoka.',
            'markup_percent' => 'Podaj procent od 0 do 999,99.',
        ],
    ],
];
