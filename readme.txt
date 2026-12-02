=== Sell.AI Returns - Zwroty i Reklamacje ===
Contributors: creatywniwsiecipl
Tags: woocommerce, zwroty, reklamacje, rękojmia, sklep
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.8.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Returns and complaints for WooCommerce: online withdrawal from the contract, statutory warranty claims and legal deadlines under Polish consumer law.

== Description ==

**Sell.AI Returns** is a complete returns (withdrawal from a distance contract) and complaints (statutory warranty) system for WooCommerce stores, built around Polish consumer law.

= Free features =

* **Online withdrawal from the contract** – the customer withdraws without giving a reason: picks the products, confirms the statement with a "Confirm withdrawal" button and immediately receives an e-mail with the full statement and the date and time it was submitted
* Withdrawal button in My Account, a link in the order e-mails and on the thank-you page (also for guests, no login needed) and a `[sellai_withdrawal_link]` shortcode for the footer or menu
* Complaint form for other issues (defect, transport damage, wrong item) with photo attachments
* Admin panel for managing and resolving requests
* Automatic e-mail notifications for the customer and the store
* Request status tracking
* Integration with WooCommerce orders
* Refunds and stock restoration once a request is accepted – with a button or automatically on a status change (can be switched off if you handle refunds in another tool)
* HPOS (High-Performance Order Storage) compatible
* Cart and Checkout Blocks compatible
* **No limits** on the number of return and complaint requests

= Sell.AI Returns Pro =

Upgrade to **Sell.AI Returns Pro** for AI features and integrations:

* AI analysis of requests: request type, abuse risk, preliminary legal assessment and a recommendation
* AI-drafted replies to the customer
* Choice of AI provider: OpenAI or Anthropic (your own API key)
* Base. integration – automatic return creation, two-way status sync and an AI summary in a return extra field
* InPost return labels and return codes

[Learn more →](https://trysellai.com/zwroty-reklamacje-woocommerce)

The plugin interface is in Polish.

== Installation ==

1. Upload the `sell-ai-returns` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin in the Plugins menu in WordPress.
3. Make sure WooCommerce is installed and active.
4. Go to **Zwroty/Reklamacje** (Returns/Complaints) in the WordPress admin menu.

== Frequently Asked Questions ==

= Does the plugin support online withdrawal from the contract? =

Yes. The customer can withdraw without giving a reason: from the button in My Account, from the link in the order e-mail or on the thank-you page (also without an account), or by entering the order number and e-mail address. After clicking "Confirm withdrawal" they receive a confirmation with the full statement and its date and time. The feature is meant to help stores meet the requirements of Article 11a of Directive 2011/83/EU (introduced by Directive (EU) 2023/2673) – have a lawyer review your store's setup before treating it as compliant.

= How do I add a withdrawal link to the footer or menu? =

Insert the `[sellai_withdrawal_link]` shortcode (for example in a Shortcode block in the footer). Custom label: `[sellai_withdrawal_link label="Odstąpienie od umowy"]`. First choose the page with the form in Zwroty → Ustawienia → Wygląd formularza (Returns → Settings → Form appearance).

= Which laws does the plugin follow? =

The plugin handles withdrawal from distance contracts (Article 27 of the Polish Consumer Rights Act) including the exceptions in Article 38, statutory warranty complaints (Article 556 and following of the Polish Civil Code) and the 14-day deadline for responding to a complaint. The plugin is not legal advice – have your terms and procedures reviewed by a lawyer.

= Are customer attachments protected? =

Yes. Files are stored in `wp-content/uploads/sellai-returns/` under random names and are available only to store staff and the customer who submitted the request. On Apache servers direct access is blocked by an `.htaccess` file. On Nginx servers add the rule `location ^~ /wp-content/uploads/sellai-returns/ { deny all; }` to your configuration.

= Does the free version have limits? =

No. The free version is fully functional and has no limit on the number of return or complaint requests.

= Does the plugin work on multisite? =

Yes. Each site in the network has its own requests and settings; the tables are created the first time the plugin runs on a site. The "delete data on uninstall" option removes the data of the current site.

== Screenshots ==

1. Return request form seen by the customer
2. Admin panel – list of requests
3. Request detail view

== Changelog ==

= 1.8.2 =
* Admin: the plugin icon replaces the "R" letter in the panel header, matching the other Sell.AI plugins.
* Admin: WordPress notices now appear below the panel header instead of inside it.

= 1.8.1 =
* Compatibility: tested with WordPress 7.2. "Tested up to" is now declared only in readme.txt, as required by Plugin Check.
* Fix: uninstall removes only Sell.AI Returns temporary data – name patterns are now escaped, so they can no longer match other plugins' entries. Leftover refund locks are removed too.
* The plugin description on WordPress.org is now in English (the Polish version is provided as a translation).

= 1.8.0 =
* Nowość: zwrot środków i przywracanie stanów magazynowych w WooCommerce po uznaniu zgłoszenia (Ustawienia → Zwrot środków i stany). Trzy tryby: wyłączony (domyślnie — np. gdy zwroty obsługujesz w Base. lub ERP), przycisk „Zwróć środki i przywróć stan” w szczegółach zgłoszenia lub automatycznie po zmianie statusu na „Zaakceptowane” albo „Zamknięte”.
* Refund tworzony przez `wc_create_refund()` z ilościami i kwotami pozycji zgłoszenia (po rabatach, z podziałem na stawki VAT); osobne przełączniki dla zwrotu kwoty i przywracania stanu, przywracanie stanu domyślnie zależne od powodu zwrotu (towar wadliwy i uszkodzony nie wraca na stan; odstąpienie od umowy wraca).
* Reklamacje: wybór sposobu rozpatrzenia (zwrot pieniędzy, obniżenie ceny, naprawa, wymiana) — przy naprawie i wymianie nie ma zwrotu środków, a tryb automatyczny pomija reklamacje bez decyzji.
* Odstąpienie od całego zamówienia automatycznie zaznacza zwrot kosztu dostawy (art. 32 UPK).
* Ochrona przed podwójnym zwrotem: ID zwrotów zapisywane przy zgłoszeniu, uwzględniane częściowe ilości i pozycje zwrócone wcześniej w WooCommerce, blokada przed równoległym wykonaniem.
* Notatka w zamówieniu i w zgłoszeniu oraz nowy hook `sellai_returns_refund_created` dla integracji magazynowych.
* Zmiany statusu pobrane z Base. (Pro) domyślnie nie uruchamiają automatycznego zwrotu, by uniknąć podwójnego przywrócenia stanu (wymaga Sell.AI Returns Pro 1.0.2 lub nowszego).
* Zwrot przez bramkę płatności — wkrótce w wersji Pro.
* Plan zwrotu przyjmuje `notes` (filtr `sellai_returns_refund_plan`) — Pro pokazuje tu potrącenie kosztu etykiety zwrotnej InPost.
* Pro: etykiety i kody zwrotu InPost (ShipX — zwrot do Paczkomatu sklepu, Szybkie Zwroty — kod bez drukowania na adres sklepu) — wymaga Sell.AI Returns Pro 1.1.0.

= 1.7.1 =
* Poprawka: w formularzu zgłoszenia pole „Powód dla tego produktu” pokazuje się tylko przy zaznaczonych produktach (wcześniej było widoczne przy wszystkich produktach zamówienia).

= 1.7.0 =
* Nowość: odstąpienie od umowy online. Formularz zaczyna się od wyboru „Odstąpienie od umowy” albo „Reklamacja lub inny problem”. Odstąpienie nie wymaga podania przyczyny ani opisu: klient wybiera produkty (także częściowo), widzi treść oświadczenia i zatwierdza je przyciskiem „Potwierdź odstąpienie”.
* Nowość: przycisk w Moim koncie (napis konfigurowalny), link z kluczem zamówienia w e-mailach WooCommerce i na stronie podziękowania — klient bez konta trafia od razu do oświadczenia dla swojego zamówienia, bez logowania i bez kodu. Klienci bez linku podają numer zamówienia i adres e-mail (kod z e-maila opcjonalnie).
* Nowość: osobne e-maile dla odstąpienia — potwierdzenie dla klienta z pełną treścią oświadczenia, datą i godziną, instrukcją odesłania towaru i zasadami zwrotu płatności oraz powiadomienie dla sklepu z terminem zwrotu płatności. Podgląd obu w ustawieniach.
* Nowość: ustawienia w zakładce Prawo konsumenckie — włączenie funkcji, napis przycisku, miejsca wyświetlania, okres dostępności (domyślnie 30 dni po zrealizowaniu zamówienia), instrukcja odesłania towaru. Shortcode `[sellai_withdrawal_link]`.
* Panel: filtr „Odstąpienia od umowy”, termin „Zwrot płatności do” i treść oświadczenia w szczegółach zgłoszenia.
* Wyjątki z art. 38 działają dla pojedynczych produktów (klient może odstąpić od pozostałych) i dla wariantów produktów.
* Zalogowani klienci nie muszą już podawać kodu z e-maila; zgłoszenie jest zawsze przypisane do konta właściciela zamówienia.
* Potwierdzenie odstąpienia trafia zawsze także na adres e-mail z zamówienia, nawet jeśli w oświadczeniu podano inny adres.
* Funkcja odstąpienia jest domyślnie włączona — po aktualizacji panel pokazuje jednorazową informację z linkiem do ustawień. Można ją wyłączyć w Zwroty → Ustawienia → Prawo konsumenckie; wtedy przyciski działają jak w wersji 1.6.0.
* Poprawka: nad listą zgłoszeń widać zakładki „Wszystkie | Kosz” — zgłoszenia przeniesione do kosza można znów przeglądać, przywracać i trwale usuwać (zakładki nie wyświetlały się od wersji 1.4.0).
* Poprawki: reklamacje przyjmowane tylko dla zamówień o dozwolonym statusie (sprawdzane także po stronie serwera); zwroty pieniędzy wykonane w WooCommerce pomniejszają ilość możliwą do odstąpienia; lista zamówień w formularzu obejmuje faktycznie ostatnie 2 lata.

= 1.6.0 =
* Bezpieczeństwo: zalogowany klient widzi w formularzu wyłącznie zamówienia złożone ze swojego konta (wcześniej także zamówienia innych osób z tym samym adresem e-mail rozliczeniowym).
* Bezpieczeństwo: sekcja „Zwroty i reklamacje” w Moim koncie pokazuje tylko zgłoszenia złożone z tego konta; zgłoszenia w koszu są ukryte.
* Bezpieczeństwo: dane produktów w zgłoszeniu są odczytywane z zamówienia po stronie serwera, a nie przyjmowane z przeglądarki.
* Poprawka: notatka wewnętrzna przy zmianie statusu nie jest już widoczna dla klienta; klient widzi tylko wiadomości oznaczone jako widoczne dla niego.
* RODO: załączniki są przechowywane w chronionym katalogu pod losowymi nazwami i udostępniane tylko obsłudze sklepu oraz właścicielowi zgłoszenia. Wcześniej wgrane pliki są przenoszone automatycznie.
* RODO: pliki są usuwane razem ze zgłoszeniem i przy odinstalowaniu; kody weryfikacyjne starsze niż 24 godziny są codziennie usuwane; dodano tekst do polityki prywatności.
* Opis wtyczki zaktualizowany: usunięto funkcje, których wtyczka nie zawiera (dokument potwierdzenia PDF, analiza zdjęć, zaawansowane statystyki, role wielu użytkowników).
* Bezpieczeństwo: kody weryfikacyjne są przechowywane jako skrót (hash), liczba prób jest liczona atomowo, a wysyłkę kodów ogranicza dodatkowo limit na adres IP.
* RODO: dodano narzędzia WordPressa do eksportu i usuwania danych osobowych (Narzędzia → Eksport / Usuwanie danych osobowych).
* E-maile z potwierdzeniem zawierają datę i godzinę złożenia zgłoszenia.
* Na serwerach Nginx ekran ustawień pokazuje regułę blokującą bezpośredni dostęp do załączników.
* Opis nie przedstawia już wtyczki jako zgodnej z dyrektywą UE 2023/2673 — opisuje obsługiwane przepisy (odstąpienie od umowy, rękojmia, terminy).
* Pełny tekst licencji GPLv2, nagłówek „Requires Plugins: woocommerce”, zaktualizowany plik tłumaczeń (.pot).

= 1.5.6 =
* Zgodność: przetestowano z WordPress 7.1.

= 1.5.5 =
* Opis wtyczki, instrukcja instalacji i FAQ na stronie WordPress.org są teraz po polsku; zaktualizowano tagi (słowa kluczowe) na polskie.

= 1.5.4 =
* Renamed the plugin display name to "Sell.AI Returns - Zwroty i Reklamacje" for clarity in Polish search results (plugin slug and text domain are unchanged).

= 1.5.3 =
* Added a `sellai_returns_after_request_deleted` action, fired when a request is permanently deleted, so Sell.AI Returns Pro can clean up its own per-request data (see Pro changelog).

= 1.5.2 =
* Fixed the Status badge in the admin request list overflowing into the Termin (deadline) column on longer status labels (e.g. "W trakcie rozpatrywania"). Same fix applied to the customer-facing "My Account" status badge. Widened the Status column slightly for breathing room.

= 1.5.1 =
* Fixed the customer-facing return form's Ajax fallback to never hardcode the `/wp-admin/admin-ajax.php` path (broke on subdirectory installs); it now reads a server-rendered `admin_url()` value instead.
* Renamed an internal session transient from the generic `sar_session_` prefix to `sellai_returns_session_`, per WordPress.org plugin review guidelines on unique, prefixed option/transient names.

= 1.5.0 =
* Removed the monthly request limit — the free plugin is now fully functional with no cap on returns/complaints (WordPress.org Guideline 5 compliance).
* Base. integration moved to Sell.AI Returns Pro. The free settings screen now exposes generic extension points; Pro adds the Integrations tab, Base. sync and the request-detail return link.

= 1.4.0 =
* Trash (soft delete) — deleted requests now go to a Trash bin instead of being removed immediately. A new "Kosz" view in the requests list lets you restore them or delete permanently, available as both row and bulk actions. Trashed requests are hidden from the customer "My returns" view and from the dashboard counters.

= 1.3.0 =
* Pro: AI analysis now runs automatically in the background when a new request is submitted and the "automatyczna analiza AI" toggle is enabled.

= 1.2.0 =
* Feature: Base. integration — automatic return creation in Base. on request submission; bidirectional status sync (Plugin→Base. immediately, Base.→Plugin via hourly WP-Cron); status mapping UI; loop-prevention flag.
* Feature: Per-product return reason — customers select a reason per product; global legal basis is derived automatically (warranty / withdrawal / transport damage / mixed).
* Enhancement: Product price in request displayed using WooCommerce currency formatting settings.
* Fix: Base. cron sync — clamped last_log_id to minimum 1 (Base. API rejected 0).

= 1.1.0 =
* Feature: "Zwroty i reklamacje" section in WooCommerce My Account — customers can view all their return and complaint requests with type and status badges.
* Feature: Logged-in customers skip OTP email verification when accessing the form from My Account.

= 1.0.0 =
* Feature: "Zwrot / Reklamacja" button in WooCommerce My Account — orders list and order detail page.
* Feature: Logged-in customers skip email OTP verification when accessing the form from My Account.
* Feature: Base. integration — automatic status sync and bidirectional order notes.
* Enhancement: Admin settings — new Integrations tab (Base. API key, status mapping, sync log).
* Enhancement: Admin settings — returns form page selector activates My Account button automatically.
* Compatibility: WordPress 7.0, WooCommerce 10.8.

= 0.6.0 =
* Fix: OTP verification email deliverability — added From/Reply-To headers using site admin email so SPF passes on all hosting environments.
* Fix: OTP email now sends as multipart (HTML + plain text) to avoid spam filtering on Gmail and other providers.
* Fix: Order value in admin detail view displayed raw HTML instead of formatted price.
* Fix: Request description in detail view was center-aligned due to theme CSS bleeding.
* Fix: Request type badge in list view overflowed into Status column on long labels.
* Fix: Product thumbnail missing in request detail view (image field not saved in products_json).
* Enhancement: Loading spinner on Send Code, Verify, and Submit buttons during AJAX calls.

= 0.5.0 =
* First public release.
* Customer-facing form: order lookup by email + order number, email verification code, photo attachments.
* Admin panel: request list with filters, detail view with AI analysis panel (Pro), status management.
* Automated email notifications for customers and merchants.
* PDF confirmation document generation.
* WooCommerce HPOS and Cart/Checkout Blocks compatibility.
* Sell.AI Returns Pro integration: AI classification, vision analysis, response drafts.

= 0.4.0 =
* AI analysis integration and license gating for Pro features.
* Admin detail view: sidebar panel with AI-generated insights.

= 0.3.0 =
* PDF generation and email notification system.
* Request status workflow with customisable labels.

= 0.2.0 =
* Admin request list table with search, filters and bulk actions.
* WooCommerce order data integration in request detail view.

= 0.1.0 =
* Initial internal release — plugin foundation and database schema.

== Upgrade Notice ==

= 1.1.0 =
Adds "Zwroty i reklamacje" section to WooCommerce My Account. After updating, go to Settings → Permalinks and save to refresh rewrite rules (or the plugin handles it automatically on first load).

= 1.0.0 =
First stable release. Adds My Account integration button, Base. sync, and WordPress 7.0 / WooCommerce 10.8 compatibility.

= 0.6.0 =
Email deliverability fix for OTP verification codes. Recommended update for all users.
