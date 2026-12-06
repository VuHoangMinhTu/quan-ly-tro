# Bảo mật BeeHouse

## Threat model và kiến trúc

Trình duyệt React gọi API Laravel qua HTTPS. Sanctum xác thực bearer token. Controller và service giới hạn truy vấn trong phạm vi nhà trọ trước khi truy cập MySQL hoặc kho file riêng. Google, SMTP, PayOS và liên kết ký công khai có ranh giới tin cậy riêng. Tài sản cần bảo vệ gồm phiên đăng nhập, CCCD, hợp đồng, chữ ký, công nợ, cọc, thông tin QR và khóa tích hợp. Các mối đe dọa chính gồm bot gửi yêu cầu hàng loạt, credential stuffing, chiếm phiên, đọc chéo nhà trọ, upload độc hại và webhook giả mạo.

| Mã | Quy tắc | Trạng thái |
| --- | --- | --- |
| SEC-AUTH-001 | Token mới có thời hạn mặc định 7 ngày. Logout xóa token hiện tại, đặt lại mật khẩu xóa hết, đổi mật khẩu thu hồi các phiên khác. Token cũ giữ hạn ban đầu. | Đã triển khai và kiểm thử trên SQLite |
| SEC-AUTH-002 | OAuth dùng Socialite state và PKCE qua web session. Phiên state dài tối đa 5 phút. Mã trao đổi tồn tại tối đa 2 phút, dùng một lần, cần verifier từ tab khởi tạo. | Đã triển khai, kiểm thử bằng Google fixture, chờ staging thực |
| SEC-RATE-001 | Giới hạn theo IP, email đã chuẩn hóa hoặc user ID tùy điểm cuối. Phản hồi 429 có Retry-After. Webhook và ký công khai có chính sách riêng. | Đã triển khai, kiểm thử với cache kiểm thử. IP và store production chờ xác nhận. |
| SEC-ACCESS-001 | Backend xác nhận quan hệ sở hữu, phân công hiện tại và quan hệ cha-con. Quyền quản trị nhà trọ chỉ dành cho chủ sở hữu. | Đã triển khai ở các luồng được liệt kê trong hồ sơ kiểm chứng |
| SEC-DATA-001 | Giữ file nhạy cảm trong kho riêng, API trả private/no-store, tắt debug production, giữ bí mật ngoài Git. | Đã triển khai phía ứng dụng, CDN và VPS chờ xác nhận |
| SEC-LOG-001 | Sự kiện do khách kích hoạt tối đa một bản ghi mỗi loại mỗi phút trên cache chung. Log thanh toán thủ công sau giao dịch chỉ có ID nội bộ, log SQL production chỉ có SQLSTATE. | Đã triển khai phía ứng dụng, chờ kiểm tra log hạ tầng |
| SEC-INFRA-001 | Chỉ tin proxy theo danh sách cụ thể, bảo vệ origin, cấm cache API và diễn tập phục hồi. | Đề xuất trước khi xác nhận staging và production |

Hồ sơ phát hiện, bằng chứng và kết quả kiểm thử nằm trong [SECURITY_AUDIT.md](SECURITY_AUDIT.md). Điều kiện triển khai, checklist rollback và phục hồi nằm trong [SECURITY_DEPLOYMENT.md](SECURITY_DEPLOYMENT.md).

## Authentication và giới hạn mặc định

| Phạm vi | Ngưỡng |
| --- | --- |
| Login | 30 yêu cầu/phút/IP. 5 mật khẩu sai/phút/email+IP. Thành công xóa bộ đếm sai của cặp đó, giữ IP budget. |
| Đăng ký | 3 yêu cầu/10 phút/IP |
| Quên mật khẩu | 3 yêu cầu/10 phút/email và 15/10 phút/IP |
| Gửi lại xác minh | 3 yêu cầu/5 phút/email và 12/5 phút/IP |
| Đặt lại mật khẩu | 5 yêu cầu/10 phút/email và 15/10 phút/IP |
| Google redirect, callback, exchange | Theo thứ tự 15, 30, 20 yêu cầu/phút/IP, mỗi bước có bộ đếm riêng |
| API xác thực | 120 yêu cầu/phút/user, chung với dashboard |
| Tạo phòng hàng loạt | 5 yêu cầu/phút/user, chung cho hai điểm tạo |
| Xuất hồ sơ cư trú | 10 yêu cầu/phút/user, chung cho CT01 và văn bản ở nhờ |

Điều chỉnh bằng biến `SECURITY_*` trong [mẫu env](../backend-api/.env.example). Khóa email được băm HMAC sau khi trim và chuyển chữ thường. Forgot/resend luôn trả cùng nội dung đối với email hợp lệ dưới ngưỡng. Đăng ký còn thông báo trùng email để giữ luồng form hiện hành. Webhook PayOS tiếp tục xác minh chữ ký và không đi qua limiter login. Limiter ký, OTP và import hiện có tiếp tục áp dụng.

Google ưu tiên định danh ổn định theo `sub`. V1 chỉ tự liên kết tài khoản BeeHouse đã xác minh email và chưa gắn Google khi Google có thẩm quyền với email Gmail hoặc Workspace. Tài khoản mới qua Google cũng áp dụng điều kiện email có thẩm quyền. Người dùng Google dùng email bên thứ ba có thể đăng ký bằng email BeeHouse. Liên kết hiện có theo `sub` vẫn dùng được nếu Google trả email đã xác minh. [Google identity claims](https://developers.google.com/identity/openid-connect/reference) · [Google email authority](https://developers.google.com/identity/gsi/web/reference/html-reference)

## Chuyển sang Sanctum SPA cookie

Đề xuất riêng cho đợt sau. Trước hết xác nhận SPA/API cùng site, danh sách domain stateful, CORS với credentials và chính sách cookie HttpOnly, Secure, SameSite=Lax. Dùng `/sanctum/csrf-cookie` và header XSRF cho thao tác thay đổi dữ liệu. Triển khai song song theo nhóm thử nghiệm, kiểm tra CSRF, phiên đa tab, Google, logout và 401. Sau khi đo tỷ lệ chuyển đổi, dừng cấp bearer từ SPA, dọn localStorage và thu hồi bearer cũ theo lịch thông báo. Chuẩn bị rollback theo nhóm, giữ khả năng xác thực bằng bearer còn hiệu lực trong giai đoạn chuyển tiếp.
