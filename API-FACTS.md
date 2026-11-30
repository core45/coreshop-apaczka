# Apaczka API v2 facts (research, 2026-11-29)

Sources (all fetched 2026-11-29):
- DOCS = https://api-docs.apaczka.pl (the old https://panel.apaczka.pl/dokumentacja_api_v2.php only returns a JS redirect to /introduction; api-v2-docs.apaczka.pl also redirects here). Markdown of a page is at <page>.md. The endpoint-by-endpoint reference pages (/reference/v2-legacy/*) are a JS single-page app with no .md and no fetchable OpenAPI spec, so their request/response examples were NOT read directly.
- SDK = official PHP SDK https://github.com/Alsendo/AlsendoOneSDK (commit 0764afea9e251347ce3629374154bd19c68988e0, composer alsendo/alsendo-one-sdk), linked as official from DOCS /introduction. Request/response shapes below come from its client code, DTO fromArray()/toArray() and unit tests. No github.com/apaczka org exists (404); the only other repo found was third-party Beziworld/laravel-apaczka (not used).
- No Russian services involved.

## Transport and envelope (CONFIRMED)
- Production base: https://www.apaczka.pl/api/v2/ ; sandbox: https://panel-sandbox.apaczka.pl/api/v2/ (DOCS /guides/testing). Sandbox lacks tracking/ and dispatch_code/, points/ may time out.
- Every call: HTTP POST, Content-Type application/x-www-form-urlencoded, exactly 4 fields: app_id, request (payload JSON string), expires (unix ts), signature. (DOCS /legacy/hmac-signing)
- Every response is HTTP 200. Real outcome in body (DOCS /legacy/error-semantics):
  success: {"status":200,"message":"","response":{...}}
  error:   {"status":400,"message":"Invalid signature","response":null}
  Check body status !== 200. A per-method list of status codes/messages is NOT published (DOCS has a TODO). Only confirmed message example: "Invalid signature" (status 400). Other codes: UNCONFIRMED.
- Empty-payload calls (service_structure/, order/{id}/, waybill/{id}/, cancel_order/{id}/, dispatch_code/{id}/, tracking/{wb}/) send request = "{}" (SDK: json_encode((object)$params), AlsendoClient.php request()).
- Unknown payload keys are silently ignored (DOCS /guides/best-practices): dimensions are dimension1/2/3, not length/width/height.
- order_send is NOT idempotent; retrying a timeout can duplicate orders. Prices are integers in groszy.

## Signature (CONFIRMED)
Quote DOCS /legacy/hmac-signing: "The string to sign is four values joined with ':'  app_id : route : request : expires ... route is the method path including path parameters and the trailing slash - e.g. order_send/, points/INPOST/, or waybill/123456/. The signature is the lowercase-hex HMAC-SHA256 of that string, keyed with your app_secret."
Code (same page, and SDK src/Auth/SignatureGenerator.php): 
  $stringToSign = sprintf('%s:%s:%s:%s', $appId, $route, $payload, $expires); $signature = hash_hmac('sha256', $stringToSign, $appSecret);
- Route WITH trailing slash, no leading slash, host not signed.
- expires = time() + 900; docs: "Unix timestamp until which the request is valid (max +15 minutes)"; SDK uses +900.
- Sign exactly the string sent as request.

## Endpoints (route -> request JSON -> response keys). All responses are wrapped: {"status":200,"message":"","response":<below>}

### service_structure/  (SDK getServiceStructure; DOCS /guides/order-lifecycle step 1)
Request: {}
response keys (SDK ServiceStructure::fromArray): services (array; each item has at least service_id, name, supplier per DOCS best-practices example; full item shape UNCONFIRMED), options (map key => {type,name,desc}), package_type (map key => {type,desc}), points_type (list), pickup_type (map key => {type,desc}), unit_type (map key => {type,desc}).
Note: the legacy cURL example in DOCS /legacy/implementation-examples uses $service['id'] while best-practices uses $service['service_id'] - conflict, UNCONFIRMED which; read defensively.

### order_valuation/  (SDK getValuation)
Request: {"order": <same order object as order_send>}
Response: response.price_table = map keyed by service_id => {price, price_gross, options:[{option_id,name,price,price_gross}], shipments:[{price,price_gross}]} (all ints, groszy). service_id may be omitted in the request to price all services (DOCS changelog 2026-09-07 "price a shipment without service_id").

### order_send/  (SDK sendOrder)
Request: {"order": {
  "service_id": int,
  "address": {"sender": ADDR, "receiver": ADDR},
  "shipment": [ {"shipment_type_code":"PACZKA","weight":2.5,"dimension1":40,"dimension2":30,"dimension3":20,"content":..,"comment":..,"customs_data":[..]} ],   (kg, cm; legacy example uses "is_nstd":0 and no shipment_type_code)
  "pickup": {"type":"SELF"} | {"type":"COURIER","date":"Y-m-d","hours_from":"HH:MM","hours_to":"HH:MM"},
  "notification": {...settings}, "cod": {"amount":..,"currency":..,"bankaccount":..,"bankaccount_id":..},
  "option": {...}, "shipment_value": .., "content": "..", "comment": "..", "is_zebra": .., "push_tracking_url": "https://..."
}}
ADDR keys: name, contact_person, email, phone, line1, line2, postal_code, city, country_code, foreign_address_id, state_code, is_residential (bool), foreign_address_subtype. Parcel-point drop-off/delivery: SELF + foreign_address_id (DOCS /guides/pickups; id from points/). Receiver point: foreign_address_id on receiver (SDK Address; exact receiver-point semantics UNCONFIRMED in DOCS text read).
Response: response.order = OrderShort: id (int), service_id, service_name, waybill_number, pickup_number (nullable), tracking_url, status (e.g. NEW), shipments_count, content, comment, receiver (ADDR), created, delivered (nullable), externalId (boolean false when absent), supplier (may be empty on sandbox). Quote (legacy example): $created = apaczka_request('order_send/', $order); $orderId = $created['order']['id'];

### order/{id}/  (SDK getOrder)
Request: {}   Response: response.order = {id, supplier, service_id, service_name, waybill_number, pickup:{type,date,hours_from,hours_to,address_id}, pickup_number, tracking_url, status, shipments_count, shipments:[{shipment_type_code,weight,weight_billable,length,width,height,content,comment,waybill_number,is_nstd,price,price_vat,price_gross}], content, comment, sender ADDR, receiver ADDR, created, delivered, price, price_var (sic; VAT rate), price_gross, cod (false|int), cod_currency, declaration_value (false|int), externalId}. (SDK falls back to the bare response if "order" is absent.) Timestamps for order fields are Europe/Warsaw, not ISO (SDK CHANGELOG).

### orders/  (SDK getOrders)
Request: {"page":1,"limit":25}  (max 25 per page). Response: response.orders = [OrderShort...].

### waybill/{order_id}/  (SDK getWaybill)  CONFIRMED
Request: {}  Response: {"waybill":"<base64 PDF>","type":"pdf"}  (SDK test: ['waybill'=>'base64pdfdata==','type'=>'pdf']).
Encoding: BASE64. Quote DOCS /guides/order-lifecycle: "Every document is returned base64-encoded" and file_put_contents('label.pdf', base64_decode($waybill->getWaybill())); legacy example: "The document is base64-encoded PDF ... base64_decode($waybill['waybill'])". Cancelled orders return an API error for waybill and turn_in.

### turn_in/  (SDK getTurnIn)  CONFIRMED key, encoding by SDK docblock
Request: {"order_ids":[123,456]}  Response: {"turn_in":"<base64 PDF>"}  (SDK TurnInResponse reads $data['turn_in']; test ['turn_in'=>'base64pdfdata==']).
Encoding: BASE64 PDF. Quote SDK AlsendoClient.php: "Get batch confirmation document (turn-in protocol). Returns PDF as base64." and README "Get batch turn-in confirmation as base64-encoded PDF"; DOCS order-lifecycle: "Every document is returned base64-encoded ... Turn-in confirmation for a batch of parcels handed to one courier".

### dispatch_code/{order_id}/  (extra)
Request {}  Response {"order_id":int,"dispatch_code":string|null}. Not on sandbox.

### pickup_hours/  (SDK getPickupHours; DOCS /guides/pickups)
Request: {"postal_code":"05-500","service_id":65} (service_id optional).
Response: {"postal_code":"..","hours":{ "<Y-m-d>": {"date":"..","services":{...}} }}  -> hours is a map keyed by date; inner "services" shape UNCONFIRMED (SDK keeps it as untyped array).

### cancel_order/{id}/  (SDK cancelOrder)
Request: {}  Response: body ignored by SDK (status 200 = cancelled; response content UNCONFIRMED). Only possible until carrier takes over; otherwise error envelope (DOCS order-lifecycle). Error message text UNCONFIRMED.

### points/{type}/  (SDK getPoints) CONFIRMED key
Request: {"country_code":"PL","subtype":"<optional>"}; {type} = supplier code e.g. INPOST, DPD, DHL (route example points/INPOST/ in DOCS).
Response key: response.points - "The API returns points as a 1-indexed object map" (SDK comment), each item: type, subtype, name, foreign_address_id, address{line1,line2,street,house_number,flat_number,postal_code,city,state_code,country_code,longitude,latitude}, image_url, open_hours, option_cod, option_send, option_deliver, additional_info, distance. Selected id goes into address.sender|receiver.foreign_address_id (DOCS pickups). Not documented: list size limits/pagination, valid {type} list, subtype values (UNCONFIRMED).

### tracking/{waybill_number}/  (polling) CONFIRMED
DOCS /guides/tracking: "Without the SDK: POST tracking/<waybill_number>/". Keyed by carrier waybill number (order_send waybill_number), not order id. Not available on sandbox.
Request {}  Response: {"service":"<service name>","data":[{"status":"IN_TRANSIT","status_original":"..","description":"..","place":"..","updated_at":"2026-07-21T08:15:00+00:00"}...]} newest first; ISO 8601 UTC. (SDK TrackingResponse/TrackingEvent; legacy example iterates $tracking['data'] with status, description, updated_at.)
Polling statuses: NEW, PICKUP, IN_TRANSIT, DELIVERED, DELIVERED_NO_SYSTEM, EXCEPTION, RETURNED_TO_SHIPPER, CANCELLED, CORRECTION, UNKNOWN.

### Push tracking webhook  CONFIRMED
Registration: per order via order.push_tracking_url, or app-level default URL in panel WebAPI settings (per-order wins). Platform POSTs JSON to your URL on every status change; redelivers until you answer HTTP 200; handler must be idempotent; "statuses may be an empty array".
Payload (DOCS /guides/tracking):
{"signature":"3f1c..e9a0","response":{"orderNumber":"123456789","statuses":[{"status":"ON_THE_WAY","updatedAt":"2026-10-06T00:45:00","trackingOperatorStatuses":[{"status":"IT","description":"In transit","place":"Warszawa","updatedAt":"2026-10-06T00:45:00"}]}]}}
- orderNumber = Apaczka order id (from order_send), not the waybill. SDK also reads optional response.trackingNumber and response.operator and operator status field statusDetailed (not in the DOCS sample; treat as optional).
- Timestamps "Y-m-d\TH:i:s" no offset, Europe/Warsaw.
Signature (DOCS + SDK src/Webhook/PushTrackingWebhook.php): HMAC-SHA256, key app_secret of the app that created the order, over sprintf('%s::%s:', $appId, $json) i.e. "{app_id}::{json}:" where $json = json_encode($body['response'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_LINE_TERMINATORS) (re-encoded response object; key order as received). Compare with hash_equals; mismatch -> 400.
Webhook statuses: NEW, READY_TO_SEND, ADVISING, POSTED, ON_THE_WAY, OUT_FOR_DELIVERY, READY_TO_PICKUP, DELIVERED, WAITING_FOR_PAYOUT, SENT (=COD payout, not parcel sent), AVIZO, REMINDER_SENT, OTHER, UNKNOWN, PICKUP_EXPIRED, RETURNED, CANCELED (one L), CLAIMED.

## Removed from public docs
pickup/{order_id}/ and batch_pickup/ were removed from the reference on 2026-10-08 (DPD only, privileged); the SDK still contains them. Order COURIER pickup via order_send pickup.type=COURIER instead.

## UNCONFIRMED summary
- Full error status/message catalogue per method.
- Raw reference-page JSON examples (SPA not fetchable); shapes derived from official SDK instead.
- services[] item exact keys (id vs service_id), pickup_hours inner services shape, cancel_order response body, points valid types/subtypes/limits, exact validation error texts, whether a webhook retry has a max count/backoff.


## Map widget
CONFIRMED from https://panel.apaczka.pl/dokumentacja_api_v2_mapa.php (fetched 2026-11-29):
- new ApaczkaMap({app_id, onChange, criteria, center, zoom, hideServicesCod, filterServicesCod, countryCode='PL'}).
- criteria is an ARRAY of {field, operator, value}; fields services_sender, services_receiver, services_cod (bool); operators eq, in. Example {field:'services_receiver', operator:'eq', value:true}.
- setFilterSupplierAllowed(allowed[], defaultActive[]?); show({center, zoom, point:{foreign_access_point_id, supplier}, address:{street, city}}) can be called repeatedly.
- onChange(record) fires on cancel too (record falsy); record has foreign_access_point_id, name.
- Supplier codes: DHL_PARCEL, DPD, INPOST, POCZTA, UPS. setFilterServicesCod(bool) toggles the COD filter later.
