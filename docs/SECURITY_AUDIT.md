# Kiểm toán bảo mật BeeHouse V1

## Review độc lập trước release

Nhánh `feature/security-hardening-v1`, HEAD `92fb02a861556e7dc0c02f09dfc6d54ee8bdad60`. Phạm vi đầu vào gồm 25 tệp sửa và 9 tệp untracked. Không thấy credential production trong phần diff đã đọc. Khóa fixture PayOS và giá trị cấu hình mẫu dành cho môi trường kiểm thử. Các kết quả V1 bên dưới là lịch sử, không thay cho kiểm chứng của vòng này.

| ID | Phát hiện mới hoặc kiểm tra lại | Kết luận |
| --- | --- | --- |
| R-01 | Tài khoản không có landlord gây lỗi null ở `TenantController`, `BoardingHouseController`, `ServiceController` và các đường dẫn sở hữu lồng nhau. | Thêm guard hoặc scope qua quan hệ landlord cho controller nhà, dịch vụ, người thuê, mục hóa đơn, dịch vụ/phòng, người ở, bậc giá, công tơ và chỉ số. Test kiểm tra các đường dẫn OWNER trả 404 trong khi manager vẫn đọc được tầng được giao. |
| R-02 | `PreventApiCaching` chỉ được gắn sau khi khớp route, nên các lỗi routing bên ngoài nhóm API thiếu bảo đảm private/no-store. | Áp dụng ở handler exception API và giữ middleware cho response thông thường. Test riêng cho route API không khớp và 429. |
| R-03 | Mỗi lần increment của DatabaseStore dùng khóa hàng, nhưng `tooManyAttempts` và `hit` là hai thao tác. Với login, việc kiểm tra mật khẩu nằm giữa hai thao tác; bộ đếm email+IP không tạo trần cứng khi request trùng thời điểm. | Còn mở. Đo burst và độ trễ trên staging trước khi xác nhận ngưỡng. Dùng challenge/risk signal cho traffic đáng ngờ theo fingerprint ngắn hạn thay vì hard lock toàn email. Theo dõi false positive theo NAT cho cả login, resend và forgot. Người dùng đổi IP vẫn bị giới hạn theo IP/cặp riêng, vì vậy chỉ các bucket có email độc lập chống được hành vi phân tán ở cấp ứng dụng. |
| R-04 | OAuth state được xác minh qua session, PKCE do Socialite tạo, browser verifier chỉ gửi qua body exchange. Marker dùng một lần ở DatabaseStore dựa vào insert có unique key. Ở một browser đang dùng cùng session, lần khởi tạo mới có thể thay state của lần trước. | Không đổi liên kết lịch sử. Fixture chỉ chứng minh hành vi trong test. Kiểm tra riêng hai tab, hai browser, cookie/Lax qua redirect thật, concurrent exchange giữa hai worker và luồng tài khoản Workspace trên staging. |
| R-05 | Hai điểm `dangerouslySetInnerHTML` nhận HTML đóng băng đã lưu. Commit đầu tiên của tài liệu phiên bản hóa `1f8f2ee` đã dùng renderer làm sạch mẫu và escape biến. Chữ ký hiện dùng ảnh lấy qua route riêng. Hash snapshot xác nhận tính toàn vẹn theo byte. | Chưa kiểm chứng nguồn gốc và nội dung toàn bộ tài liệu lịch sử. Kiểm tra bản sao đã tách dữ liệu nhạy cảm dựa vào allowlist và CSP. Giữ nguyên HTML đóng băng, hash và chữ ký khi xác minh. |
| R-06 | PayOS ghi nguyên trường transaction time khi không parse được. Google callback có debug console ở chế độ dev. | Đã thay log PayOS bằng tên sự kiện giới hạn tần suất và bỏ debug console. Cần kiểm tra Nginx/PHP-FPM/APM loại query, fragment và body khỏi log. |
| R-07 | Dashboard và Billing V2 dùng chung hạn 120/phút/user. Dashboard guard không ghi last-used của token, nhưng database cache limiter vẫn ghi cache. | Chưa đo tải thực theo người dùng hoặc nhiều tab và chuỗi truy vấn sau thao tác Billing V2. So sánh p95, tỷ lệ 429 và tải cache/DB với baseline trước khi chốt triển khai. |

Phạm vi dữ liệu sở hữu đã đối chiếu lại gồm picker CCCD theo workspace, tài liệu theo contract scope, QR theo thư mục owner, CT01 qua scope nhà và payment/deposit qua quan hệ phòng–nhà. Kiểm thử quyền đại diện đã chạy cùng bộ regression. Cần đối chiếu dữ liệu lịch sử nếu phát hiện liên kết cha-con sai hoặc khoản thanh toán xuất hiện ngoài nhà hợp lệ. Không dùng production để tạo dữ liệu kiểm thử.

Tệp chỉnh trong vòng review

- Controller `BoardingHouseController.php`, `TenantController.php`, `ServiceController.php`, `InvoiceItemController.php`, `RoomServiceController.php`, `RoomTenantController.php`, `ServicePriceTierController.php`, `UtilityMeterController.php` và `UtilityReadingController.php`.
- Backend `bootstrap/app.php`, `PreventApiCaching.php` và `PayOSService.php`.
- Frontend `GoogleCallbackPage.jsx`.
- Kiểm thử `SecurityHardeningApiTest.php`.
- Tài liệu `SECURITY_AUDIT.md` và `SECURITY_DEPLOYMENT.md`.

### Thu hồi dần token cũ

Trên staging, thống kê số lượng token `expires_at IS NULL` theo tuổi và thời điểm dùng cuối bằng truy vấn chỉ đọc, không trích token hash hoặc dữ liệu định danh. Dùng ngày tạo làm tín hiệu bổ sung vì guard dashboard không cập nhật `last_used_at`. Sau khi thống nhất chính sách và thông báo người dùng, áp hạn theo từng nhóm nhỏ, theo dõi 401 và tỷ lệ đăng nhập lại trước khi mở rộng. Giữ khóa APP_KEY. Vòng review này không sửa token lịch sử.

### Kết quả kiểm chứng của vòng review

| Kiểm tra | Kết quả |
| --- | --- |
| PHP backend SQLite cô lập, memory limit CLI 512 MB | 834 đạt, 0 lỗi, 5 case dành riêng MySQL, 6.313 assertions |
| MySQL 8.4 loopback cô lập | 5/5 case Billing V2 concurrency đạt, 93 assertions. Không dùng để kết luận về đồng thời của OAuth hoặc cache limiter. |
| OAuth và rate limit với Laravel database cache trên SQLite | 11/11 đạt, 117 assertions, gồm normalization, forwarded header không tin cậy, Retry-After và policy cache lỗi. |
| Frontend | 284/284 test đạt, build và lint exit 0, vẫn có cảnh báo build/lint. |
| Composer | Audit toàn bộ/runtime 0 advisory, platform PHP 8.3.36 đạt. Không cập nhật lockfile trong vòng review. |
| npm | Audit toàn bộ 0 advisory. Lệnh `--omit=dev` gặp lỗi endpoint registry. Bulk API chính thức trả HTTP 200 với 0 advisory trên 151 tên package runtime trong lockfile. |
| Pint và `git diff --check` | Đạt. Git báo lưu ý chuẩn hóa LF/CRLF. |

**READY FOR STAGING.** Gate production vẫn mở cho Google thật và session/cache nhiều worker, burst theo IP/NAT và tải Dashboard/Billing V2, kiểm tra kho HTML lịch sử và CSP, xác minh redaction ở hạ tầng, PHP-FPM và diễn tập rollback. Xem [SECURITY_DEPLOYMENT.md](SECURITY_DEPLOYMENT.md).

Revision nền `92fb02a861556e7dc0c02f09dfc6d54ee8bdad60`. Mức độ Critical, High, Medium, Low hoặc Unverified. Các dòng trong bảng chỉ bản nền.

| ID | Mức | Bằng chứng | Ảnh hưởng | Xử lý | Trạng thái / test |
| --- | --- | --- | --- | --- | --- |
| A-01 | High | `routes/api.php:42–59`, `AuthController.php:54–67` | Thiếu giới hạn login và register | Hạn theo IP và lỗi theo email+IP, header Retry-After | Đã kiểm thử, `SecurityHardeningApiTest` |
| A-02 | High | `GoogleAuthController.php:20–42,60–77` | Thiếu state, liên kết email chưa kiểm chứng, mã trao đổi đọc và xóa riêng | State theo phiên, PKCE, mã một lần theo verifier của tab, xác minh claim | Đã kiểm thử với Google fixture, `GoogleOAuthSecurityTest`, `DemoContractCreationApiTest`. Google thật và liên kết lịch sử còn chờ xác minh |
| A-03 | Medium | `AuthController.php:93–125` | Resend phân biệt trạng thái email, forgot thiếu giới hạn độc lập theo email | Phản hồi chung, thêm hạn email/IP | Đã kiểm thử, `SecurityHardeningApiTest`, `PasswordManagementApiTest`, `VerifyEmailNotificationTest` |
| A-04 | Medium | `config/sanctum.php`, `AuthController.php:67`, `front-end/src/api/session.js:7–18` | Token mặc định sống vô thời hạn, localStorage làm tăng ảnh hưởng của XSS | Hạn dùng riêng cho token mới, kế hoạch cookie | Đã kiểm thử hết hạn và thu hồi, `SecurityHardeningApiTest` và `AuthApiTest`. Cookie SPA còn đề xuất |
| A-05 | Low | `PayOSPaymentController.php:35–55`, `PayOSService.php:177–180,216–219,407–410,446–448`, `bootstrap/app.php:139` | Log chữ ký lỗi thiếu giới hạn, exception SDK/SQL có thể chứa chi tiết nhạy cảm | Chỉ ghi mã sự kiện, kiểu lỗi SDK hoặc SQLSTATE. Giữ xác minh chữ ký, không đổi reconciliation | Đã triển khai. `PayOSApiTest` chạy chữ ký fixture qua SDK, từ chối chữ ký sai và kiểm tra chỉ ghi một sự kiện mẫu. Log PHP-FPM/CDN/APM cần kiểm tra trên staging |
| A-06 | Unverified | `bootstrap/app.php:30–36`, `config/signing.php`, `config/cache.php` | IP và đồng bộ limiter phụ thuộc triển khai | Xác minh theo runbook | Chưa xác minh production |
| A-07 | High | `backend-api/composer.lock`, Composer audit của revision nền | 19 advisory trên 9 package, trong đó 18 advisory runtime. Hai nhãn High từ advisory là Symfony HTTP Foundation và CommonMark. Khả năng ảnh hưởng phụ thuộc luồng sử dụng từng package | Cập nhật đúng các dependency bị ảnh hưởng và Laravel Prompts theo constraint mới, giữ nguyên manifest | Đã cập nhật; audit lockfile toàn bộ và runtime đều 0 |
| A-08 | Low | `RoomController.php:239–252`, `PayOSPaymentController.php:17–23` | Thiếu landlord có thể trả 500 khi truy cập tài nguyên chỉ dành chủ nhà | Giới hạn truy vấn theo quan hệ chủ nhà hoặc từ chối 404 trước truy vấn | Đã sửa Room/bulk và tạo PayOS. Regression bulk giả lập OWNER/MANAGER trong `ExistingBoardingHouseBulkRoomsApiTest` |
| A-09 | Medium | `RegisterRequest.php:24`, `AuthController.php:54–65` | Đăng ký hiển thị email trùng. Login sai có cùng nội dung nhưng độ trễ có thể khác giữa email không tồn tại và mật khẩu sai | V1 giảm tần suất; cần chốt UX đăng ký đồng nhất và đo timing theo hash production | Còn mở, `AuthApiTest` ghi nhận hợp đồng API hiện tại |
| A-10 | Unverified | `TenantController.php:26`, `ServiceController.php:72`, `BoardingHouseController.php:133–143`, controller tài nguyên đời cũ | Một số truy vấn giả định user có landlord. Một số FormRequest kiểm tra khóa tham chiếu trước khi hành động scope resource | Kiểm tra 404/403 cho tài khoản lịch sử thiếu landlord và các trường nested trước khi chuẩn hóa | Còn mở ở endpoint đời cũ ngoài A-08 |
| A-11 | Low | `routes/api.php` nhóm Sanctum, các response dữ liệu thuê/cư trú | Không phải tất cả API cùng chính sách cache | Đặt private/no-store tại nhóm API, giữ header riêng của ký và tải ảnh | Đã triển khai, `SecurityHardeningApiTest` xác minh `/api/me`. Bypass cache CDN chờ xác nhận |
| A-12 | Medium | `TenantImportService.php:49–56`, `TenantImportModal.jsx:101` | Preview gửi CCCD đầy đủ dù trình duyệt chỉ hiển thị hậu tố; confirm đọc hồ sơ phiên từ backend | Preview chỉ trả bốn số cuối của CCCD hợp lệ. Phiên import và confirm dùng giá trị gốc như trước | Đã triển khai, `TenantImportApiTest` kiểm tra response đã che và DB vẫn nhận giá trị đầy đủ |

Chưa xác minh được phát hiện Critical tại các ranh giới đã đọc. Mức High trong advisory thư viện là mức công bố, không phải kết luận về khả năng kích hoạt trong BeeHouse. Cấu hình production, truy cập Google thực, rollout browser và quyền trên dữ liệu lịch sử chưa được quan sát.

## Ma trận quyền theo tài nguyên

Ma trận xét một tài nguyên thuộc nhà của Owner A. Manager được phân công còn hiệu lực. Khi Manager hoặc Owner B cũng có nhà riêng, họ tiếp tục có quyền OWNER trên chính nhà đó. Các cell chỉ tóm tắt luồng đã đọc và test đại diện, danh mục route bên dưới ghi nhận phần còn cần phủ test theo từng tổ hợp.

| Nhóm hoạt động | Guest | Owner A | Manager được phân công | Owner B | Manager bị thu hồi | Bằng chứng |
| --- | --- | --- | --- | --- | --- | --- |
| CRUD nhà/phòng, bulk phòng | 401 | Có | 404 | 404 | 404 | `BoardingHouseController`, `RoomController`, `ExistingBoardingHouseBulkRoomsApiTest` |
| Tầng, giường KTX | 401 | Có | Có trên nhà được giao | 404 | 404 | `FloorController`, `BedController`, `BoardingHouseAccessService` |
| Tuyển và thu hồi quản lý | 401 | Có | 403 | 404 | 404 | `BoardingHouseManagerController`, `BoardingHouseManagerApiTest` |
| CRUD/import người thuê của chủ | 401 | Có | Ngoài phạm vi CRUD/import của Owner A | Ngoài phạm vi hoặc 404 | Ngoài phạm vi hoặc 404 | `TenantController`, `TenantImportController`, `TenantImportApiTest` |
| Tenant lookup và CCCD | 401 | Lookup và tìm CCCD trong workspace của mình | Lookup hồ sơ gắn với nhà được phép. Kết quả picker chỉ trả tên, điện thoại và nơi ở theo scope | Không có dữ liệu A | Không có dữ liệu A | `TenantLookupController:35–108`, `TenantLookupApiTest` |
| Hợp đồng, bàn giao, tài liệu | 401 | Có theo trạng thái | Các thao tác được ủy quyền, có kiểm tra người đại diện theo luồng | 404 | 404 | `ContractController`, `ContractHandoverApiTest`, `ContractLifecycleApiTest`, `ContractDocumentsApiTest` |
| Mẫu pháp lý, gia hạn | 401 | Quản lý mẫu riêng và gia hạn theo quy tắc | Không quản lý mẫu hay gia hạn của Owner A. Mẫu dùng chung có quy tắc hiển thị riêng | Không truy cập mẫu riêng hoặc hợp đồng A | Như user độc lập | `ContractTemplateService`, `ContractDocumentsApiTest`, `ContractRenewalApiTest` |
| Ký, ảnh chữ ký | 401 với API nội bộ. Luồng public cần link hợp lệ và OTP theo bước | Có theo vai trò ký | Quản lý được ủy quyền, việc ký cần đúng đại diện. Void dành cho chủ | 404 ở luồng nội bộ | 404 ở luồng nội bộ | `ContractSigningService`, `ContractSigningApiTest` |
| Công tơ, dịch vụ, Billing V2 | 401 | Có theo trạng thái và feature flag | Đọc utility ledger theo nhà, các ghi sổ và tài chính cần quyền sở hữu | 404 | 404 | `UtilityMeterController`, `BillingV2Controller`, `BillingV2ApiTest` |
| Hóa đơn, items, thanh toán, cọc, trả phòng | 401 | Có theo quy tắc trạng thái và kỳ | Có luồng đọc hóa đơn/thanh toán theo nhà. Ghi thanh toán và thao tác tài chính của Owner A bị từ chối | 404 | 404 | `InvoiceController`, `PaymentController`, `BillingV2ApiTest`, `DashboardApiTest` |
| Cấu hình PayOS, tải QR | 401 | Cấu hình thuộc workspace cá nhân. QR hóa đơn thuộc phạm vi đọc hóa đơn | Cấu hình thuộc workspace riêng nếu có. Không được cấu hình cho Owner A | Cấu hình workspace riêng | Cấu hình workspace riêng, mất quyền theo nhà cũ | `LandlordPaymentSettingsController`, `InvoicePaymentInfoService`, `PayOSApiTest` |
| Hồ sơ cư trú, CT01, ở nhờ | 401 | Có | Có theo nhà được giao | 404 | 404 | `ResidenceDeclarationService`, `ResidenceDeclarationApiTest` |
| Dashboard và phân tích | 401 | Có | Chỉ nhà đang được giao và nhà riêng nếu có | Chỉ dữ liệu của B và nhà được giao hợp lệ | Nhà đã thu hồi biến mất | `DashboardService`, `DashboardApiTest`, `DashboardAnalyticsTest` |

## Dữ liệu và nhập liệu

- Biểu thức SQL tĩnh hoặc dùng binding tại các điểm raw đã kiểm tra. `DashboardService.php:106–107` bind thời điểm, `ContractTemplateService.php:28–29` dùng biểu thức tĩnh. Còn cần rà soát thay đổi raw SQL về sau theo từng dịch vụ.
- `ContractDocumentSheet.jsx` và `FrozenContractHtml.jsx` chèn HTML. Đường tạo mẫu dùng `ContractTemplateHtml.php:17–92` với danh sách thẻ/thuộc tính cho phép và `ContractTemplateRenderer.php:15,78` để làm sạch/escape. Các ảnh chữ ký có endpoint và scope riêng. Cần đối chiếu bản tài liệu lịch sử và CSP trên staging.
- Upload QR giới hạn 5 MB với MIME, ảnh và kích thước, tải theo prefix ID từ server (`LandlordPaymentSettingsController.php:41–62`, `InvoicePaymentInfoService.php:130–139`). Import Excel giới hạn 5 MB, 1.000 dòng dữ liệu và kiểm tra cấu trúc/kích thước ZIP (`TenantImportController.php:26–35`, `TenantImportService.php:129,373–394`). Bulk phòng giới hạn 200 và lưu trong transaction. Picker giới hạn qua FormRequest; danh sách người thuê đời cũ có thể trả toàn bộ dữ liệu workspace, cần đánh giá response, CCCD và chuyển pagination cùng UI.
- Không thấy endpoint dùng URL do người dùng gửi để backend tải mạng trong các luồng QR/import/template đã đọc. Nhà cung cấp OAuth và PayOS có host cấu hình hoặc do thư viện định nghĩa. Kiểm tra SSRF toàn bộ dependency và website chỉ khi có staging phù hợp.
- Xem khóa giao dịch và xử lý idempotency trong `PaymentController`, `PayOSService` và Billing V2. Năm case trong `BillingV2MysqlConcurrencyTest` đạt trên container MySQL 8.4 local cô lập.
- `config/cors.php` cho phép origin frontend cấu hình, giữ bearer mode. `Retry-After` được expose. Log 404 do scope không cố phân biệt foreign với ID chưa tồn tại. Amenity vẫn là danh mục dùng chung cho người xác thực theo thiết kế hiện tại. Xem quyền ghi và quota danh mục nếu có yêu cầu cô lập theo workspace.

## Kiểm chứng local

| Kiểm tra | Kết quả |
| --- | --- |
| SQLite in-memory, PHP 8.3.36, PHP memory limit 512 MB | 832 đạt, 0 lỗi, 5 skip dành riêng MySQL, 6.295 assertions |
| MySQL 8.4 trong container loopback riêng | Chạy bổ sung cả 5 case concurrency, 5 đạt, 93 assertions |
| Frontend Node 20.20.2 | 284 đạt, 0 lỗi, 0 skip |
| Frontend build và lint | Cả hai exit 0. Vite cảnh báo kích thước bundle, Oxlint có cảnh báo ngoài phạm vi |
| Pint và `git diff --check` | Đạt |
| Composer 2.11.3, lockfile toàn bộ và runtime | 19 advisory toàn bộ và 18 runtime ở baseline; sau cập nhật cả hai 0, platform requirements đạt |
| npm audit, toàn bộ và runtime | Cả hai 0 advisory |

Lượt baseline SQLite đầu tiên dừng ở memory limit CLI 128 MB trong bài import lớn. Bảng ghi kết quả chạy sau triển khai ở 512 MB. Google OAuth dùng Guzzle fixture và có đường chạy với Laravel database cache trên DB kiểm thử. PayOS dùng SDK với khóa fixture. Test đã tách dữ liệu khỏi hệ thống thật. Còn chờ Google/browser staging, cache giữa workers theo topology thật, IP qua proxy, profile log, CSP và kiểm tra cấu hình production.

## Danh mục route

177 route ứng dụng từ `php artisan route:list --path=api --except-vendor --json`. Cột xác thực là middleware, quyền resource nằm trong các controller/service và bảng quyền ở trên. `GET/HEAD` được tính là một route.

| HTTP | Route | Handler | Xác thực |
| --- | --- | --- | --- |
| `GET/HEAD` | `/api/amenities` | `AmenityController@index` | sanctum |
| `POST` | `/api/amenities` | `AmenityController@store` | sanctum |
| `POST` | `/api/auth/forgot-password` | `AuthController@forgotPassword` | Công khai / kiểm tra riêng |
| `GET/HEAD` | `/api/auth/google/callback` | `GoogleAuthController@callback` | Công khai / kiểm tra riêng |
| `POST` | `/api/auth/google/exchange` | `GoogleAuthController@exchange` | Công khai / kiểm tra riêng |
| `GET/HEAD` | `/api/auth/google/redirect` | `GoogleAuthController@redirect` | Công khai / kiểm tra riêng |
| `PUT` | `/api/auth/password` | `AuthController@changePassword` | sanctum |
| `POST` | `/api/auth/reset-password` | `AuthController@resetPassword` | Công khai / kiểm tra riêng |
| `PUT` | `/api/beds/{id}` | `BedController@update` | sanctum |
| `POST` | `/api/billing-v2/boarding-houses/{id}/monthly-invoices` | `BillingV2Controller@monthly` | sanctum |
| `GET/HEAD` | `/api/billing-v2/boarding-houses/{id}/monthly-options` | `BillingV2Controller@monthlyOptions` | sanctum |
| `POST` | `/api/billing-v2/contracts/{id}/bed-invoices` | `DormitoryBedInvoiceController@store` | sanctum |
| `POST` | `/api/billing-v2/contracts/{id}/checkout` | `BillingV2Controller@checkout` | sanctum |
| `POST` | `/api/billing-v2/contracts/{id}/deposits` | `BillingV2Controller@deposit` | sanctum |
| `POST` | `/api/billing-v2/contracts/{id}/settlement-confirmation` | `BillingV2Controller@confirmSettlement` | sanctum |
| `POST` | `/api/billing-v2/invoices/{id}/issue` | `BillingV2Controller@issue` | sanctum |
| `POST` | `/api/billing-v2/meters/{id}/checkpoints` | `BillingV2Controller@checkpoint` | sanctum |
| `POST` | `/api/billing-v2/meters/{id}/period-boundaries` | `BillingV2Controller@periodBoundaries` | sanctum |
| `POST` | `/api/billing-v2/meters/{id}/period-boundaries/correct` | `BillingV2Controller@correctPeriodBoundaries` | sanctum |
| `GET/HEAD` | `/api/billing-v2/rooms/{id}` | `BillingV2Controller@show` | sanctum |
| `POST` | `/api/billing-v2/rooms/{id}/generate` | `BillingV2Controller@generate` | sanctum |
| `POST` | `/api/billing-v2/rooms/{id}/monthly-invoices` | `BillingV2Controller@monthlyRoom` | sanctum |
| `POST` | `/api/billing-v2/rooms/{id}/monthly-recalculations/preview` | `BillingV2Controller@previewMonthlyDraft` | sanctum |
| `POST` | `/api/billing-v2/rooms/{id}/monthly-recalculations/{token}/confirm` | `BillingV2Controller@confirmMonthlyDraft` | sanctum |
| `GET/HEAD` | `/api/billing-v2/status` | `BillingV2Controller@status` | sanctum |
| `GET/HEAD` | `/api/boarding-houses` | `BoardingHouseController@index` | sanctum |
| `POST` | `/api/boarding-houses` | `BoardingHouseController@store` | sanctum |
| `POST` | `/api/boarding-houses/with-rooms` | `BoardingHouseController@storeWithRooms` | sanctum |
| `GET/HEAD` | `/api/boarding-houses/{boardingHouseId}/floors` | `FloorController@index` | sanctum |
| `POST` | `/api/boarding-houses/{boardingHouseId}/floors` | `FloorController@store` | sanctum |
| `GET/HEAD` | `/api/boarding-houses/{boardingHouseId}/rooms` | `RoomController@index` | sanctum |
| `POST` | `/api/boarding-houses/{boardingHouseId}/rooms` | `RoomController@store` | sanctum |
| `POST` | `/api/boarding-houses/{boardingHouseId}/rooms/bulk` | `RoomController@storeBulk` | sanctum |
| `PUT` | `/api/boarding-houses/{boardingHouseId}/rooms/order` | `RoomController@reorder` | sanctum |
| `GET/HEAD` | `/api/boarding-houses/{boardingHouseId}/services` | `ServiceController@index` | sanctum |
| `POST` | `/api/boarding-houses/{boardingHouseId}/services` | `ServiceController@store` | sanctum |
| `GET/HEAD` | `/api/boarding-houses/{id}` | `BoardingHouseController@show` | sanctum |
| `PUT` | `/api/boarding-houses/{id}` | `BoardingHouseController@update` | sanctum |
| `DELETE` | `/api/boarding-houses/{id}` | `BoardingHouseController@destroy` | sanctum |
| `PUT` | `/api/boarding-houses/{id}/contract-schedule` | `ContractController@schedule` | sanctum |
| `GET/HEAD` | `/api/boarding-houses/{id}/managers` | `BoardingHouseManagerController@index` | sanctum |
| `PUT` | `/api/boarding-houses/{id}/managers` | `BoardingHouseManagerController@update` | sanctum |
| `GET/HEAD` | `/api/boarding-houses/{id}/residence-profile` | `ResidenceProfileController@show` | sanctum |
| `PUT` | `/api/boarding-houses/{id}/residence-profile` | `ResidenceProfileController@update` | sanctum |
| `GET/HEAD` | `/api/boarding-houses/{id}/utility-ledger` | `BillingV2Controller@utilityLedger` | sanctum |
| `GET/HEAD` | `/api/contract-templates` | `ContractTemplateController@index` | sanctum |
| `POST` | `/api/contract-templates` | `ContractTemplateController@store` | sanctum |
| `GET/HEAD` | `/api/contract-templates/demos/{type}` | `ContractTemplateController@demo` | sanctum |
| `POST` | `/api/contract-templates/preview` | `ContractTemplateController@preview` | sanctum |
| `GET/HEAD` | `/api/contract-templates/{id}` | `ContractTemplateController@show` | sanctum |
| `PUT` | `/api/contract-templates/{id}` | `ContractTemplateController@update` | sanctum |
| `DELETE` | `/api/contract-templates/{id}` | `ContractTemplateController@destroy` | sanctum |
| `PUT` | `/api/contract-templates/{id}/status` | `ContractTemplateController@status` | sanctum |
| `POST` | `/api/contract-templates/{id}/versions` | `ContractTemplateController@version` | sanctum |
| `GET/HEAD` | `/api/contracts/{id}` | `ContractController@show` | sanctum |
| `PUT` | `/api/contracts/{id}` | `ContractController@update` | sanctum |
| `DELETE` | `/api/contracts/{id}` | `ContractController@destroy` | sanctum |
| `GET/HEAD` | `/api/contracts/{id}/document` | `ContractDocumentController@show` | sanctum |
| `GET/HEAD` | `/api/contracts/{id}/document/preview` | `ContractDocumentController@preview` | sanctum |
| `GET/HEAD` | `/api/contracts/{id}/document/signed` | `ContractSigningController@signed` | sanctum |
| `POST` | `/api/contracts/{id}/finalize` | `ContractDocumentController@finalize` | sanctum |
| `GET/HEAD` | `/api/contracts/{id}/handover-check-in` | `ContractHandoverController@show` | sanctum |
| `POST` | `/api/contracts/{id}/handover-check-in` | `ContractHandoverController@store` | sanctum |
| `PUT` | `/api/contracts/{id}/handover-check-in` | `ContractHandoverController@update` | sanctum |
| `POST` | `/api/contracts/{id}/handover-check-in/confirm` | `ContractHandoverController@confirm` | sanctum |
| `PUT` | `/api/contracts/{id}/occupants/{occupantId}/move-out` | `ContractController@moveOut` | sanctum |
| `POST` | `/api/contracts/{id}/renewals` | `ContractController@renew` | sanctum |
| `PUT` | `/api/contracts/{id}/room` | `ContractController@changeRoom` | sanctum |
| `POST` | `/api/contracts/{id}/service-adjustments` | `ContractServiceController@adjust` | sanctum |
| `GET/HEAD` | `/api/contracts/{id}/services` | `ContractServiceController@index` | sanctum |
| `PUT` | `/api/contracts/{id}/services` | `ContractServiceController@update` | sanctum |
| `POST` | `/api/contracts/{id}/services/{termId}/stop` | `ContractServiceController@stop` | sanctum |
| `GET/HEAD` | `/api/contracts/{id}/sign/lessor` | `ContractSigningController@context` | sanctum |
| `POST` | `/api/contracts/{id}/sign/lessor` | `ContractSigningController@sign` | sanctum |
| `POST` | `/api/contracts/{id}/sign/lessor/request-otp` | `ContractSigningController@requestOtp` | sanctum |
| `POST` | `/api/contracts/{id}/sign/lessor/verify-otp` | `ContractSigningController@verifyOtp` | sanctum |
| `GET/HEAD` | `/api/contracts/{id}/signature-events` | `ContractSigningController@status` | sanctum |
| `GET/HEAD` | `/api/contracts/{id}/signatures/{signatureId}/image` | `ContractSigningController@image` | sanctum |
| `GET/HEAD` | `/api/contracts/{id}/signing` | `ContractSigningController@status` | sanctum |
| `POST` | `/api/contracts/{id}/signing-requests` | `ContractSigningController@store` | sanctum |
| `POST` | `/api/contracts/{id}/signing-requests/resend` | `ContractSigningController@resend` | sanctum |
| `POST` | `/api/contracts/{id}/signing/void` | `ContractSigningController@void` | sanctum |
| `PUT` | `/api/contracts/{id}/status` | `ContractController@status` | sanctum |
| `GET/HEAD` | `/api/dashboard` | `DashboardController` | sanctum |
| `GET/HEAD` | `/api/dashboard/analytics` | `DashboardController@analytics` | dashboard-read-only |
| `GET/HEAD` | `/api/dashboard/summary` | `DashboardController@summary` | dashboard-read-only |
| `POST` | `/api/email/verification-notification` | `AuthController@resendVerification` | Công khai / kiểm tra riêng |
| `GET/HEAD` | `/api/email/verify/{id}/{hash}` | `Closure` | Công khai / kiểm tra riêng |
| `PUT` | `/api/invoice-items/{id}` | `InvoiceItemController@update` | sanctum |
| `DELETE` | `/api/invoice-items/{id}` | `InvoiceItemController@destroy` | sanctum |
| `GET/HEAD` | `/api/invoices/{id}` | `InvoiceController@show` | sanctum |
| `PUT` | `/api/invoices/{id}` | `InvoiceController@update` | sanctum |
| `DELETE` | `/api/invoices/{id}` | `InvoiceController@destroy` | sanctum |
| `POST` | `/api/invoices/{id}/generate` | `InvoiceController@generate` | sanctum |
| `GET/HEAD` | `/api/invoices/{id}/payment-qr` | `InvoiceController@paymentQr` | sanctum |
| `POST` | `/api/invoices/{invoiceId}/items` | `InvoiceItemController@store` | sanctum |
| `GET/HEAD` | `/api/invoices/{invoiceId}/payments` | `PaymentController@index` | sanctum |
| `POST` | `/api/invoices/{invoiceId}/payments` | `PaymentController@store` | sanctum |
| `POST` | `/api/invoices/{invoiceId}/payos` | `PayOSPaymentController@store` | sanctum |
| `GET/HEAD` | `/api/landlord/payment-profile` | `LandlordPaymentSettingsController@profile` | sanctum |
| `PUT` | `/api/landlord/payment-profile` | `LandlordPaymentSettingsController@saveProfile` | sanctum |
| `GET/HEAD` | `/api/landlord/payment-profile/qr` | `LandlordPaymentSettingsController@qr` | sanctum |
| `POST` | `/api/landlord/payment-profile/sync-unpaid-invoices` | `LandlordPaymentSettingsController@syncUnpaidInvoices` | sanctum |
| `GET/HEAD` | `/api/landlord/payos-config` | `LandlordPaymentSettingsController@payos` | sanctum |
| `PUT` | `/api/landlord/payos-config` | `LandlordPaymentSettingsController@savePayos` | sanctum |
| `DELETE` | `/api/landlord/payos-config` | `LandlordPaymentSettingsController@deletePayos` | sanctum |
| `POST` | `/api/login` | `AuthController@login` | Công khai / kiểm tra riêng |
| `POST` | `/api/logout` | `AuthController@logout` | sanctum |
| `GET/HEAD` | `/api/me` | `AuthController@me` | sanctum |
| `GET/HEAD` | `/api/payments/{id}` | `PaymentController@show` | sanctum |
| `PUT` | `/api/payments/{id}` | `PaymentController@update` | sanctum |
| `DELETE` | `/api/payments/{id}` | `PaymentController@destroy` | sanctum |
| `POST` | `/api/register` | `AuthController@register` | Công khai / kiểm tra riêng |
| `GET/HEAD` | `/api/residence-declarations` | `ResidenceDeclarationController@index` | sanctum |
| `POST` | `/api/residence-declarations` | `ResidenceDeclarationController@store` | sanctum |
| `GET/HEAD` | `/api/residence-declarations/{id}` | `ResidenceDeclarationController@show` | sanctum |
| `PUT` | `/api/residence-declarations/{id}` | `ResidenceDeclarationController@update` | sanctum |
| `DELETE` | `/api/residence-declarations/{id}` | `ResidenceDeclarationController@destroy` | sanctum |
| `GET/HEAD` | `/api/residence-declarations/{id}/documents/residence-stay-consent` | `ResidenceDeclarationController@stayConsent` | sanctum |
| `GET/HEAD` | `/api/residence-declarations/{id}/export` | `ResidenceDeclarationController@export` | sanctum |
| `PUT` | `/api/residence-declarations/{id}/status` | `ResidenceDeclarationController@status` | sanctum |
| `GET/HEAD` | `/api/residence/boarding-houses` | `ResidenceDeclarationController@houses` | sanctum |
| `GET/HEAD` | `/api/residence/boarding-houses/{id}/rooms` | `ResidenceDeclarationController@rooms` | sanctum |
| `GET/HEAD` | `/api/residence/rooms/{id}/context` | `ResidenceDeclarationController@context` | sanctum |
| `PUT` | `/api/room-tenants/{id}` | `RoomTenantController@update` | sanctum |
| `DELETE` | `/api/room-tenants/{id}` | `RoomTenantController@destroy` | sanctum |
| `GET/HEAD` | `/api/rooms/{id}` | `RoomController@show` | sanctum |
| `PUT` | `/api/rooms/{id}` | `RoomController@update` | sanctum |
| `DELETE` | `/api/rooms/{id}` | `RoomController@destroy` | sanctum |
| `GET/HEAD` | `/api/rooms/{roomId}/beds` | `BedController@index` | sanctum |
| `POST` | `/api/rooms/{roomId}/beds` | `BedController@store` | sanctum |
| `GET/HEAD` | `/api/rooms/{roomId}/contract-context` | `ContractController@context` | sanctum |
| `GET/HEAD` | `/api/rooms/{roomId}/contracts` | `ContractController@index` | sanctum |
| `POST` | `/api/rooms/{roomId}/contracts` | `ContractController@store` | sanctum |
| `GET/HEAD` | `/api/rooms/{roomId}/invoice-contracts` | `InvoiceController@eligibleContracts` | sanctum |
| `GET/HEAD` | `/api/rooms/{roomId}/invoices` | `InvoiceController@index` | sanctum |
| `POST` | `/api/rooms/{roomId}/invoices` | `InvoiceController@store` | sanctum |
| `GET/HEAD` | `/api/rooms/{roomId}/services` | `RoomServiceController@index` | sanctum |
| `PUT` | `/api/rooms/{roomId}/services` | `RoomServiceController@update` | sanctum |
| `GET/HEAD` | `/api/rooms/{roomId}/tenants` | `RoomTenantController@index` | sanctum |
| `POST` | `/api/rooms/{roomId}/tenants` | `RoomTenantController@store` | sanctum |
| `GET/HEAD` | `/api/rooms/{roomId}/utility-meters` | `UtilityMeterController@index` | sanctum |
| `POST` | `/api/rooms/{roomId}/utility-meters` | `UtilityMeterController@store` | sanctum |
| `PUT` | `/api/service-price-tiers/{id}` | `ServicePriceTierController@update` | sanctum |
| `DELETE` | `/api/service-price-tiers/{id}` | `ServicePriceTierController@destroy` | sanctum |
| `GET/HEAD` | `/api/services/{id}` | `ServiceController@show` | sanctum |
| `PUT` | `/api/services/{id}` | `ServiceController@update` | sanctum |
| `DELETE` | `/api/services/{id}` | `ServiceController@destroy` | sanctum |
| `GET/HEAD` | `/api/services/{serviceId}/price-tiers` | `ServicePriceTierController@index` | sanctum |
| `POST` | `/api/services/{serviceId}/price-tiers` | `ServicePriceTierController@store` | sanctum |
| `GET/HEAD` | `/api/sign/{token}` | `PublicContractSigningController@show` | Công khai / kiểm tra riêng |
| `POST` | `/api/sign/{token}` | `PublicContractSigningController@sign` | Công khai / kiểm tra riêng |
| `POST` | `/api/sign/{token}/decline` | `PublicContractSigningController@decline` | Công khai / kiểm tra riêng |
| `POST` | `/api/sign/{token}/request-otp` | `PublicContractSigningController@requestOtp` | Công khai / kiểm tra riêng |
| `GET/HEAD` | `/api/sign/{token}/signatures/{signatureId}` | `PublicContractSigningController@image` | Công khai / kiểm tra riêng |
| `POST` | `/api/sign/{token}/verify-otp` | `PublicContractSigningController@verifyOtp` | Công khai / kiểm tra riêng |
| `GET/HEAD` | `/api/tenant-lookup` | `TenantLookupController@index` | sanctum |
| `GET/HEAD` | `/api/tenant-lookup/options` | `TenantLookupController@options` | sanctum |
| `GET/HEAD` | `/api/tenants` | `TenantController@index` | sanctum |
| `POST` | `/api/tenants` | `TenantController@store` | sanctum |
| `POST` | `/api/tenants/import/cancel` | `TenantImportController@cancel` | sanctum |
| `POST` | `/api/tenants/import/confirm` | `TenantImportController@confirm` | sanctum |
| `POST` | `/api/tenants/import/preview` | `TenantImportController@preview` | sanctum |
| `GET/HEAD` | `/api/tenants/import/template` | `TenantImportController@template` | sanctum |
| `GET/HEAD` | `/api/tenants/{id}` | `TenantController@show` | sanctum |
| `PUT` | `/api/tenants/{id}` | `TenantController@update` | sanctum |
| `DELETE` | `/api/tenants/{id}` | `TenantController@destroy` | sanctum |
| `GET/HEAD` | `/api/utility-meters/{id}` | `UtilityMeterController@show` | sanctum |
| `PUT` | `/api/utility-meters/{id}` | `UtilityMeterController@update` | sanctum |
| `DELETE` | `/api/utility-meters/{id}` | `UtilityMeterController@destroy` | sanctum |
| `GET/HEAD` | `/api/utility-meters/{meterId}/readings` | `UtilityReadingController@index` | sanctum |
| `POST` | `/api/utility-meters/{meterId}/readings` | `UtilityReadingController@store` | sanctum |
| `GET/HEAD` | `/api/utility-readings/{id}` | `UtilityReadingController@show` | sanctum |
| `PUT` | `/api/utility-readings/{id}` | `UtilityReadingController@update` | sanctum |
| `DELETE` | `/api/utility-readings/{id}` | `UtilityReadingController@destroy` | sanctum |
| `POST` | `/api/webhooks/payos` | `PayOSPaymentController@webhook` | Công khai / kiểm tra riêng |
| `POST` | `/api/webhooks/payos/{webhookUuid}` | `PayOSPaymentController@landlordWebhook` | Công khai / kiểm tra riêng |

## Tệp thay đổi

- Sửa [AGENTS.md](../AGENTS.md)
- Sửa [backend-api/.env.example](../backend-api/.env.example)
- Sửa [backend-api/app/Http/Controllers/Api/AuthController.php](../backend-api/app/Http/Controllers/Api/AuthController.php)
- Sửa [backend-api/app/Http/Controllers/Api/GoogleAuthController.php](../backend-api/app/Http/Controllers/Api/GoogleAuthController.php)
- Sửa [backend-api/app/Http/Controllers/Api/PayOSPaymentController.php](../backend-api/app/Http/Controllers/Api/PayOSPaymentController.php)
- Sửa [backend-api/app/Http/Controllers/Api/PaymentController.php](../backend-api/app/Http/Controllers/Api/PaymentController.php)
- Sửa [backend-api/app/Http/Controllers/Api/RoomController.php](../backend-api/app/Http/Controllers/Api/RoomController.php)
- Sửa [backend-api/app/Providers/AppServiceProvider.php](../backend-api/app/Providers/AppServiceProvider.php)
- Sửa [backend-api/app/Services/PayOSService.php](../backend-api/app/Services/PayOSService.php)
- Sửa [backend-api/app/Services/TenantImportService.php](../backend-api/app/Services/TenantImportService.php)
- Sửa [backend-api/bootstrap/app.php](../backend-api/bootstrap/app.php)
- Sửa [backend-api/composer.lock](../backend-api/composer.lock)
- Sửa [backend-api/config/cors.php](../backend-api/config/cors.php)
- Sửa [backend-api/routes/api.php](../backend-api/routes/api.php)
- Sửa [backend-api/tests/Feature/BoardingHouseManagerApiTest.php](../backend-api/tests/Feature/BoardingHouseManagerApiTest.php)
- Sửa [backend-api/tests/Feature/DemoContractCreationApiTest.php](../backend-api/tests/Feature/DemoContractCreationApiTest.php)
- Sửa [backend-api/tests/Feature/ExistingBoardingHouseBulkRoomsApiTest.php](../backend-api/tests/Feature/ExistingBoardingHouseBulkRoomsApiTest.php)
- Sửa [backend-api/tests/Feature/PayOSApiTest.php](../backend-api/tests/Feature/PayOSApiTest.php)
- Sửa [backend-api/tests/Feature/ResidenceDeclarationApiTest.php](../backend-api/tests/Feature/ResidenceDeclarationApiTest.php)
- Sửa [backend-api/tests/Feature/TenantImportApiTest.php](../backend-api/tests/Feature/TenantImportApiTest.php)
- Sửa [backend-api/tests/Feature/VerifyEmailNotificationTest.php](../backend-api/tests/Feature/VerifyEmailNotificationTest.php)
- Sửa [front-end/src/api/authApi.js](../front-end/src/api/authApi.js)
- Sửa [front-end/src/api/sessionIsolation.test.mjs](../front-end/src/api/sessionIsolation.test.mjs)
- Sửa [front-end/src/pages/auth/GoogleCallbackPage.jsx](../front-end/src/pages/auth/GoogleCallbackPage.jsx)
- Sửa [front-end/src/pages/auth/LoginPage.jsx](../front-end/src/pages/auth/LoginPage.jsx)
- Thêm [backend-api/app/Http/Middleware/PreventApiCaching.php](../backend-api/app/Http/Middleware/PreventApiCaching.php)
- Thêm [backend-api/app/Services/SecurityEventLog.php](../backend-api/app/Services/SecurityEventLog.php)
- Thêm [backend-api/config/security.php](../backend-api/config/security.php)
- Thêm [backend-api/tests/Feature/GoogleOAuthSecurityTest.php](../backend-api/tests/Feature/GoogleOAuthSecurityTest.php)
- Thêm [backend-api/tests/Feature/SecurityHardeningApiTest.php](../backend-api/tests/Feature/SecurityHardeningApiTest.php)
- Thêm [docs/SECURITY.md](../docs/SECURITY.md)
- Thêm [docs/SECURITY_AUDIT.md](../docs/SECURITY_AUDIT.md)
- Thêm [docs/SECURITY_DEPLOYMENT.md](../docs/SECURITY_DEPLOYMENT.md)
- Thêm [docs/security-nginx.conf.example](../docs/security-nginx.conf.example)
