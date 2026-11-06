=== Sell.AI Returns - Zwroty i Reklamacje ===
Contributors: creatywniwsiecipl
Tags: woocommerce, zwroty, reklamacje, rękojmia, sklep
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Zwroty i reklamacje w WooCommerce: odstąpienie od umowy, rękojmia i ustawowe terminy według polskiego prawa konsumenckiego.

== Description ==

**Sell.AI Returns** to kompletny system obsługi zwrotów (odstąpienie od umowy) i reklamacji (rękojmia) dla sklepów WooCommerce, oparty na polskim prawie konsumenckim.

= Funkcje w wersji darmowej =

* **Odstąpienie od umowy online** — klient odstępuje bez podawania przyczyny: wybiera produkty, potwierdza oświadczenie przyciskiem „Potwierdź odstąpienie” i od razu dostaje e-mail z treścią oświadczenia oraz datą i godziną jego złożenia
* Przycisk odstąpienia w Moim koncie, link w e-mailach zamówienia i na stronie podziękowania (działa także dla klientów bez konta, bez logowania), shortcode `[sellai_withdrawal_link]` do stopki lub menu
* Formularz reklamacji i innych zgłoszeń (wada, uszkodzenie, pomyłka) ze zdjęciami
* Panel administracyjny do zarządzania i rozpatrywania zgłoszeń
* Automatyczne powiadomienia e-mail (klient i sprzedawca)
* Śledzenie statusów z możliwością dostosowania
* Integracja z zamówieniami WooCommerce
* Zwrot środków (refund) i przywracanie stanów magazynowych po uznaniu zgłoszenia — przyciskiem lub automatycznie po zmianie statusu (można wyłączyć, jeśli zwroty obsługujesz w innym narzędziu)
* Zgodność z HPOS (High-Performance Order Storage)
* Zgodność z blokami Koszyka i Zamawiania (Cart & Checkout Blocks)
* **Bez limitu** zgłoszeń zwrotów i reklamacji — brak miesięcznego ograniczenia

= Sell.AI Returns Pro =

Przejdź na **Sell.AI Returns Pro**, aby uzyskać funkcje oparte na sztucznej inteligencji oraz integracje:

* Analiza zgłoszeń przez AI: typ zgłoszenia, ryzyko nadużycia, wstępna ocena prawna i rekomendacja
* Generowane przez AI szkice odpowiedzi do klienta
* Wybór dostawcy AI: OpenAI lub Anthropic (własny klucz API)
* Integracja z Base. — automatyczne tworzenie zwrotów, dwukierunkowa synchronizacja statusów i podsumowanie AI w polu dodatkowym zwrotu

[Dowiedz się więcej →](https://trysellai.com/zwroty-reklamacje-woocommerce)

== Installation ==

1. Wgraj folder `sell-ai-returns` do katalogu `/wp-content/plugins/`.
2. Aktywuj wtyczkę w menu Wtyczki w WordPressie.
3. Upewnij się, że WooCommerce jest zainstalowane i aktywne.
4. Przejdź do sekcji **Zwroty/Reklamacje** w menu administracyjnym WordPressa.

== Frequently Asked Questions ==

= Czy wtyczka ma funkcję odstąpienia od umowy online? =

Tak. Klient może odstąpić od umowy bez podawania przyczyny: z przycisku w Moim koncie, z linku w e-mailu z zamówieniem lub na stronie podziękowania (także bez konta), albo wpisując numer zamówienia i adres e-mail. Po kliknięciu „Potwierdź odstąpienie” otrzymuje potwierdzenie z treścią oświadczenia oraz datą i godziną. Funkcja ma pomóc sklepom obsłużyć wymogi art. 11a dyrektywy 2011/83/UE (wprowadzonego dyrektywą UE 2023/2673) — przed uznaniem konfiguracji sklepu za zgodną z przepisami skonsultuj ją z prawnikiem.

= Jak dodać link do odstąpienia od umowy w stopce lub menu? =

Wstaw shortcode `[sellai_withdrawal_link]` (np. w bloku „Shortcode” w stopce). Własny napis: `[sellai_withdrawal_link label="Odstąpienie od umowy"]`. Wcześniej wybierz stronę z formularzem w Zwroty → Ustawienia → Wygląd formularza.

= Na jakich przepisach opiera się wtyczka? =

Wtyczka obsługuje odstąpienie od umowy zawartej na odległość (art. 27 ustawy o prawach konsumenta) wraz z wyjątkami z art. 38, reklamacje z tytułu rękojmi (art. 556 i nast. Kodeksu cywilnego) oraz 14-dniowy termin na odpowiedź na reklamację. Wtyczka nie zastępuje porady prawnej — regulamin i procedury sklepu warto skonsultować z prawnikiem.

= Czy załączniki klientów są chronione? =

Tak. Pliki trafiają do katalogu `wp-content/uploads/sellai-returns/` pod losowymi nazwami i są udostępniane wyłącznie obsłudze sklepu oraz klientowi, który złożył zgłoszenie. Na serwerach Apache dostęp bezpośredni blokuje plik `.htaccess`. Na serwerach Nginx dodaj do konfiguracji regułę `location ^~ /wp-content/uploads/sellai-returns/ { deny all; }`.

= Czy wersja darmowa ma ograniczenia? =

Nie. Wersja darmowa jest w pełni funkcjonalna i nie ma limitu liczby zgłoszeń zwrotów ani reklamacji.

= Czy wtyczka działa w trybie multisite? =

Tak. Każda witryna w sieci ma własne zgłoszenia i ustawienia; tabele tworzą się przy pierwszym uruchomieniu na danej witrynie. Opcja usuwania danych przy odinstalowaniu czyści dane bieżącej witryny.

== Screenshots ==

1. Formularz zgłoszenia zwrotu widoczny dla klienta
2. Panel administracyjny — lista zgłoszeń
3. Widok szczegółów zgłoszenia

== Changelog ==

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
