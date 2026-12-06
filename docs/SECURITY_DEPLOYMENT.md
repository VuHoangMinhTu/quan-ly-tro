# Triển khai bảo mật BeeHouse

Trạng thái SEC-INFRA-001 là **đề xuất chờ xác minh**. Áp dụng từng lớp trên staging có dữ liệu giả lập và chốt cửa sổ triển khai trước khi thay đổi production. Mẫu [Nginx](security-nginx.conf.example) dùng để ghép vào cấu hình đang chạy sau khi xem topology, PHP-FPM, đường dẫn SPA và kiểu phục vụ API.

## Trước khi triển khai

1. Ghi nhận revision, cấu hình phiên bản đang chạy, PHP-FPM, vhost, document root, DNS, đường truy cập quản trị và health check. Chuẩn bị bản phát hành trước đó cùng tài nguyên frontend, lockfile, bản sao cấu hình và quyền đọc lại các bản sao.
2. Sao lưu MySQL nhất quán và kho file riêng chứa ảnh chữ ký/QR. Mã hóa bản sao, giữ khóa và thông tin khôi phục ngoài máy chủ ứng dụng theo quyền riêng. Phục hồi thử vào DB và storage cô lập rồi đối chiếu số lượng hóa đơn, thanh toán, cọc, hợp đồng, chữ ký và mốc công tơ. Ghi thời gian phục hồi và mức mất dữ liệu chấp nhận được.
3. Kiểm tra `APP_ENV=production`, `APP_DEBUG=false`, URL frontend/API HTTPS chính xác, callback Google được đăng ký, `SESSION_SECURE_COOKIE=true`, `SESSION_SAME_SITE=lax`, cookie host-only và HttpOnly. Giữ `APP_KEY` đang dùng. Phiên OAuth yêu cầu backend đọc được cùng kho session từ redirect đến callback.
4. Kiểm tra cache ở staging qua nhiều PHP workers. `database` với bảng `cache` và `cache_locks` hiện có là phương án mặc định. Xác nhận hai worker dùng cùng cache/prefix, cộng dồn limiter, trả Retry-After và chỉ một exchange được chấp nhận. Với nhiều VPS dùng store chia sẻ. `array` chỉ dùng kiểm thử. Theo dõi latency, kết nối và tải MySQL do ghi limiter.
5. V1 dùng các cột/bảng hiện có. Xác nhận `personal_access_tokens.expires_at`, `sessions` và `cache` tồn tại bằng kiểm tra schema chỉ đọc. Triển khai frontend và backend cùng đợt vì giao thức OAuth đã thay đổi. Giữ bản cấu hình giới hạn đã được staging kiểm chứng.

## Cloudflare và IP khách

- Bật proxy DNS cho host phục vụ HTTP, SSL **Full (strict)** với chứng chỉ origin hợp lệ và auto-renew hoặc quy trình thay chứng chỉ. Bật chống DDoS và managed WAF theo gói. Xem log hoặc làm thử trên staging trước khi chặn và ưu tiên đường dẫn login/register/recovery khi thiết lập edge rate limit.
- Bypass cache cho toàn bộ API, callback, link ký, reset password và tải ảnh riêng. Với SPA, có thể cache assets có hash. Giữ HTML entrypoint dễ cập nhật và loại route callback, ký, reset khỏi analytics thu URL đầy đủ.
- PayOS webhook cần giữ POST, headers và body nguyên trạng, chạy xác minh chữ ký ở Laravel và tránh challenge tương tác. Google callback cần điều hướng GET, cookie phiên và query gốc. Link ký công khai cần truy cập từ email, giới hạn riêng, giữ tiêu đề no-store/no-referrer và luồng OTP. Nếu xảy ra false positive, dùng ngoại lệ WAF hẹp theo host, path, method và mã rule.
- Chọn một nơi xác định client IP. Nếu Nginx nhận trực tiếp từ Cloudflare, bật Real IP với dải IPv4/IPv6 chính thức của Cloudflare và `CF-Connecting-IP`. Laravel phía sau FastCGI dùng `REMOTE_ADDR` đã chuẩn hóa. Nếu có reverse proxy HTTP nội bộ, chỉ trust địa chỉ proxy thực trong `TRUSTED_PROXIES` và kiểm tra nó ghi đè forwarded headers từ phía ngoài. Xác nhận header giả từ nguồn ngoài danh sách không thay đổi IP và HTTPS trong Laravel.
- Chuẩn bị zone-level/hostname-level Authenticated Origin Pulls hoặc Tunnel. Xác nhận chứng chỉ, SSH/console dự phòng, health check, PayOS callback, OAuth và rollback trước khi giới hạn đường vào origin. [Cloudflare origin protection](https://developers.cloudflare.com/fundamentals/security/protect-your-origin-server/) · [Cloudflare HTTP headers](https://developers.cloudflare.com/fundamentals/reference/http-headers/)

## Nginx và VPS

- PHP-FPM chỉ phục vụ Laravel qua `backend-api/public/index.php`. Kiểm tra document root, default vhost, dotfiles, bản sao cấu hình và kho private. Chặn truy cập trực tiếp vào PHP scripts khác. Nếu SPA có vhost riêng, giữ fallback SPA tách biệt với Laravel.
- Xem kích thước upload thực tế trước khi chọn `client_max_body_size`, `upload_max_filesize` và `post_max_size`. Kiểm tra import, QR và chữ ký. Xem timeout import/export, giới hạn đồng thời, HTTP/2 và các mạng NAT dùng chung trước khi siết. Xác minh lỗi 413/429 và log đã lược dữ liệu động.
- Đưa CSP vào **Report-Only** và kiểm tra Google OAuth, PayOS link, QR/blob, chart, in hợp đồng, SPA assets và mọi API origin thực. Giới hạn quyền camera, microphone và geolocation sau khi xác minh luồng cần dùng. Chỉ enforce CSP sau khi xem report, đảm bảo report collector che URL và dữ liệu nhạy cảm. Kiểm tra kế thừa header trong mọi location. HSTS chỉ tăng thời hạn sau khi chắc chắn mọi host được áp dụng phục vụ HTTPS ổn định.
- Duy trì UFW theo deny-inbound, chỉ mở HTTP(S) theo topology và SSH theo đường quản trị đã xác minh. Dùng SSH key, kiểm tra một phiên quản trị thứ hai và console dự phòng trước khi tắt password/root SSH. Dùng Fail2ban cho SSH với ngưỡng phù hợp. Giữ MySQL trên loopback hoặc mạng riêng. Dùng user MySQL riêng theo môi trường với quyền tối thiểu, tách quyền migration và runtime khi có thể.
- Cập nhật bảo mật hệ điều hành, PHP và Nginx theo lịch. Kiểm tra logrotate và cảnh báo dung lượng đĩa. Với log OAuth, reset, ký, verification và webhook, bỏ URL có query hoặc token đường dẫn tại Nginx, Cloudflare, CDN và APM. Ứng dụng ghi mã sự kiện, không cần request body. Theo dõi xu hướng 429, 401, 403 và webhook lỗi bằng metric tổng hợp.

## Checklist phát hành và rollback

1. Chạy Composer/npm audit, test/backend SQLite, frontend build/lint/test và MySQL concurrency theo CI trên DB cô lập. Xem log staging để kiểm tra redaction. Thử login hợp lệ, sai mật khẩu, Retry-After, Google thực, email verification, reset, OWNER/MANAGER, bulk, Billing V2, KTX, cọc, QR, webhook PayOS và ký OTP.
2. Sao lưu file cấu hình đang chạy. Chạy `nginx -t` trước mọi reload. Khi đổi proxy/cache, kiểm tra health và IP từ ít nhất hai mạng. Tạo Laravel config cache sau khi ôn lại giá trị env và xác nhận PHP-FPM đọc được cấu hình. Giữ tùy chọn rollback cả frontend và backend trong cùng cửa sổ.
3. Sau phát hành, kiểm tra health, tỷ lệ lỗi theo route, thông lượng mail, PayOS reconciliation, DB cache load và tỷ lệ 429. Nếu lỗi, khôi phục cặp artifact trước đó, cấu hình đã sao lưu và config cache. Kiểm tra lại Nginx trước reload. Nếu thay DNS/WAF, hoàn tác riêng rule tạo sự cố theo thứ tự và xác nhận health qua proxy.
4. Không phục hồi DB chỉ vì rollback mã. Chỉ dùng bản sao DB/file theo quy trình sự cố nếu xác nhận mất hoặc hỏng dữ liệu, sau khi đối chiếu các giao dịch đã phát sinh.

### Gate staging trước khi mở production

- Đối chiếu PHP CLI và PHP-FPM về phiên bản, extension, OPcache và quyền đọc cấu hình. PHP memory limit 512 MB chỉ dùng cho lệnh chạy test. Workflow MySQL hiện cho phép chạy thủ công và dùng cơ sở dữ liệu kiểm thử riêng.
- Kiểm tra schema chỉ đọc cho `sessions`, `cache`, `cache_locks` và `personal_access_tokens.expires_at`. Dùng `SESSION_DRIVER=database` hoặc session store dùng chung đã kiểm chứng. Dùng `CACHE_STORE=database` hoặc store atomic có persistence phù hợp, prefix riêng theo môi trường. Kiểm tra cookie OAuth Secure/HttpOnly/Lax, redirect, hai tab, browser khác và đồng thời giữa hai worker.
- Kiểm tra HTML hợp đồng lịch sử trên bộ fixture được phép, log đã lược credential, cache IP thực, burst Dashboard/Billing V2 và 429 khi dùng chung IP. Xác nhận hai artifact rollback trỏ về đúng release cũ và còn assets tương ứng. Chạy diễn tập rollback trên staging.

### Lệnh dự kiến cho release theo thư mục phiên bản

Chỉ áp dụng nếu hạ tầng đã phục vụ cả SPA và API từ cùng symlink `current`. `RELEASE_ROOT`, `RELEASE_ID`, `PREVIOUS_RELEASE` do người vận hành xác nhận theo topology đã kiểm chứng. Gói frontend dựng trước bằng URL đúng môi trường. Tạo cấu hình và cache trong release mới sau khi liên kết env/storage theo quy trình đang dùng.

```sh
set -eu
new_release="$RELEASE_ROOT/releases/$RELEASE_ID"
php -v
php --ini
cd "$new_release/backend-api"
composer check-platform-reqs --lock --no-dev
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
composer check-platform-reqs --no-dev
php artisan config:cache
test -f "$new_release/front-end/dist/index.html"
test -L "$RELEASE_ROOT/current"
test ! -e "$RELEASE_ROOT/current.next" && test ! -L "$RELEASE_ROOT/current.next"
ln -s "$new_release" "$RELEASE_ROOT/current.next"
mv -Tf "$RELEASE_ROOT/current.next" "$RELEASE_ROOT/current"
```

Sau khi chuyển symlink, xác nhận PHP-FPM đã nhận bản release và chạy health check, OAuth, Billing V2, PayOS và luồng ký. Rollback chuyển cả hai artifact qua cùng symlink.

```sh
set -eu
old_release="$RELEASE_ROOT/releases/$PREVIOUS_RELEASE"
test -f "$old_release/backend-api/vendor/autoload.php"
test -f "$old_release/front-end/dist/index.html"
test -L "$RELEASE_ROOT/current"
test ! -e "$RELEASE_ROOT/current.rollback" && test ! -L "$RELEASE_ROOT/current.rollback"
ln -s "$old_release" "$RELEASE_ROOT/current.rollback"
mv -Tf "$RELEASE_ROOT/current.rollback" "$RELEASE_ROOT/current"
```

Composer trên máy chủ luôn dùng lockfile đã kiểm chứng. Nếu SPA và API phát hành riêng, yêu cầu thao tác đổi cả hai artifact trong cùng cửa sổ với phương án rollback đã diễn tập.

## Backend CI cho security hardening V1

- `.github/workflows/backend.yml` chạy khi pull request hoặc push `main` thay đổi backend, workflow backend/MySQL hoặc tài liệu `docs/SECURITY*.md`; cũng hỗ trợ chạy thủ công. PHP 8.3, Composer 2 và extension runtime/dev được đối chiếu với `composer.lock`, thêm PDO SQLite cho test.
- Gate: `composer install --no-interaction --prefer-dist --no-progress`, `composer check-platform-reqs`, `composer audit --locked --no-dev`, toàn bộ `vendor/bin/phpunit --display-skipped` với `php -d memory_limit=512M`, rồi `vendor/bin/pint --test`. Không thay đổi test, assertion hay lockfile.
- Job dùng runner GitHub mới, không dùng secrets hoặc environment production, không sao chép `.env.example`. Dừng nếu có `.env`, `.env.testing` hoặc config cache sẵn; tạo `.env.testing` rỗng, ép `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `DB_URL` rỗng và cache/session/mail dạng array, queue sync. Kiểm tra cấu hình Laravel thực trước test. Không kết nối database production.
- Giữ nguyên `.github/workflows/billing-v2-mysql-concurrency.yml`: chỉ `workflow_dispatch`, MySQL 8 service riêng trên `127.0.0.1:13368`, database `beehouse_billing_v2_test`, user `billing_test`; `--fail-on-skipped` vẫn giữ. Các case MySQL được skip sẵn khi chạy SQLite, phải kiểm chứng riêng bằng workflow MySQL; không coi SQLite PASS là concurrency PASS.
- Đã đọc trực tiếp workflow MySQL trên GitHub `main` (blob `42d74ed41de3702e10220423f85e5ab24895805e`): có `workflow_dispatch`, checkout không ghim `ref`, không có điều kiện giới hạn nhánh. Có thể chọn `feature/security-hardening-v1` trong Actions → Run workflow → Use workflow from, sau khi revision cần kiểm tra có trên remote. Hoặc dùng `gh workflow run billing-v2-mysql-concurrency.yml --repo VuHoangMinhTu/quan-ly-tro --ref feature/security-hardening-v1`. Không tự push hoặc dispatch trong lần sửa này.
- GitHub yêu cầu workflow thủ công tồn tại trên default branch; điều kiện này đã đối chiếu trên `main`. Tham khảo: https://docs.github.com/en/actions/how-tos/manage-workflow-runs/manually-run-a-workflow . Khả năng chọn nhánh đã đối chiếu cấu hình, chưa xác nhận bằng một run thực trên GitHub.
- Xác minh local và giới hạn công cụ được ghi trong báo cáo bàn giao. Kết quả GitHub Actions trên Ubuntu vẫn là gate trước khi phát hành; CI không thay thế các gate staging phía trên và không triển khai production.
Kết quả local ngày 06/12/2026, nền `c786784`: PHP 8.3.36; toàn bộ suite SQLite 839 tests, 834 passed, 5 skipped sẵn cho MySQL, 6313 assertions (exit 0), memory limit 512 MB. Pint `--test` exit 1 với lỗi định dạng sẵn ở 36 file; chưa sửa ngoài phạm vi. Symfony YAML parser đọc hợp lệ cả ba workflow; kiểm tra trigger, PHP/Composer, SQLite và danh sách extension lockfile đạt. Chưa chạy actionlint, Composer install/platform/audit hoặc GitHub Actions thực: local thiếu Composer/actionlint và tải công cụ bị chặn mạng. Các bước Composer được cấu hình bắt buộc trong CI, chưa được ghi nhận PASS. Chưa chạy MySQL concurrency thực trong lần này.