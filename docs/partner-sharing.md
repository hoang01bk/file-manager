# Chia sẻ file cho đối tác

Ở menu dấu ba chấm của file do mình sở hữu, chọn **Chia sẻ cho đối tác** → **Tạo link chia sẻ**. Nhập username, mật khẩu, thời hạn và quyền xem/sửa. Sao chép link và gửi thông tin đăng nhập cho đối tác. Mỗi link có tài khoản riêng; không tạo tài khoản nội bộ cho đối tác.

- Xem và sửa trực tuyến hỗ trợ DOCX, XLSX, PPTX qua ONLYOFFICE; đăng nhập xong mở thẳng editor. Link gốc và các link đối tác của cùng file dùng chung phiên tài liệu để đồng chỉnh sửa realtime; mỗi người giữ danh tính và quyền riêng. Thay đổi được lưu vào file gốc và ghi lịch sử với tên người sửa.
- PDF, ảnh và video hỗ trợ xem trực tiếp. Định dạng khác có thể tải về nếu chủ file cho phép.
- Có thể đổi mật khẩu, gia hạn hoặc thu hồi từng link. Đổi thông tin yêu cầu đối tác đăng nhập lại và ngắt phiên editor cũ của link đó. Phiên đối tác tối đa 120 phút, JWT mở editor có `exp` cùng thời hạn. Trang editor kiểm tra quyền mỗi 15 giây và khi quay lại cửa sổ.
- Link không được hết hạn muộn hơn file gốc. ONLYOFFICE hợp nhất thay đổi trong cùng phiên; nếu file bị sửa trực tiếp từ bên ngoài phiên, bản lưu xung đột bị từ chối.

Khi tạo link đầu tiên, file được đánh dấu bảo vệ. Khách không còn thấy file trong danh sách nội bộ hoặc mở được URL gốc. Chủ file và người được cấp quyền chỉnh sửa nội bộ vẫn truy cập được. Thu hồi hết link **không** chuyển file trở lại công khai. Hãy lưu tài liệu đang mở trước khi tạo link đầu tiên.

## Production: Cloudflare Tunnel trên host, site trong Docker

Trong `.env`:

```dotenv
APP_URL=https://files.pms-uvi.site
PARTNER_SHARE_URL=https://share.pms-uvi.site
PARTNER_SHARE_HOST=share.pms-uvi.site
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=true
```

Giữ các biến ONLYOFFICE hiện có; URL nội bộ phải tiếp tục trỏ đến mạng Docker, không đổi thành hostname chia sẻ.

Thêm hostname `share.pms-uvi.site` vào tunnel đang phục vụ `files.pms-uvi.site`, cùng service `http://localhost:8111`. Nếu quản lý tunnel bằng file YAML trên host, cấu hình ingress tương ứng:

```yaml
ingress:
  - hostname: files.pms-uvi.site
    service: http://localhost:8111
  - hostname: share.pms-uvi.site
    service: http://localhost:8111
  - service: http_status:404
```

Giữ nguyên Host header của request; không cấu hình `httpHostHeader` thành `files.pms-uvi.site` cho hostname share. Tạo DNS route của hostname share cho đúng tunnel bằng cách đang quản lý tunnel hiện tại. Nếu tunnel quản lý trên dashboard, thêm hostname tại đó thay vì sửa YAML.

Build và cập nhật **cả app lẫn nginx**:

```powershell
docker compose -f docker-compose.prod.yml build app webserver
docker compose -f docker-compose.prod.yml up -d --no-build
```

Entrypoint app tự chạy migration `2026_12_01_000001_create_partner_shares.php` khi `LARAVEL_MIGRATE=1`. Migration thêm bảng `partner_shares`, `partner_grants` và cột bảo vệ/phiên bản trên hai bảng upload. Không xóa file hoặc bảng hiện có.

Migration `2026_12_01_000002_create_office_collaboration_tables.php` thêm `office_sessions` và `office_members`. File đã bật chia sẻ dùng callback chung, xác thực URL có chữ ký và JWT của document server. Callback không phụ thuộc thời hạn của một người tham gia: các thay đổi đã hợp nhất vẫn được lưu khi người đó hết hạn/đăng xuất. Key giữ nguyên khi force-save (`status=6`), đổi sau khi lưu cuối phiên (`status=2`).

Service `office-access` chạy `php artisan office:expire-access --watch`, quét quyền mỗi 15 giây và gửi lệnh ONLYOFFICE `drop` cho đúng thành viên hết hạn/bị thu hồi. Service chạy mặc định ở cả hai compose; không mở cổng công khai và không chạy tác vụ xóa file. Nếu ONLYOFFICE tạm mất kết nối, lần quét sau thử ngắt lại. Có thể chạy kiểm tra một lần bằng `docker compose exec app php artisan office:expire-access`. Khi deploy production, lệnh `up -d --no-build` cần chạy cả service này; nếu chỉ định danh sách service, thêm `office-access`.

Sau khi cập nhật từ phiên bản dùng key riêng cho đối tác, lưu và mở lại các editor đang mở để tất cả vào phiên chung mới.

Hostname share bị giới hạn ở hai lớp: Nginx chỉ cho trang chia sẻ, asset và đường dẫn cần thiết của ONLYOFFICE; middleware `PartnerHost` chặn route nội bộ. Cookie phiên đối tác có tên riêng và chỉ thuộc hostname đó. Đường dẫn `/storage/*` đi qua Laravel để kiểm tra quyền thay vì phục vụ trực tiếp từ disk.

Cloudflare cần bỏ cache các trang `/s/*`, `/partner-office/*`, `/storage/*` và các URL API/editor. Nếu trước đây có cache URL file gốc, purge cache cũ khi triển khai. Quyền thu hồi không thể lấy lại nội dung đã tải hoặc đã hiển thị trên máy người nhận.

Giới hạn hostname share không khóa hostname nội bộ. Nếu chỉ nhân viên được vào `files.pms-uvi.site`, cấu hình Cloudflare Access riêng cho hostname đó. Không áp dụng yêu cầu tài khoản nhân viên lên hostname share.

Nếu đổi sang hostname share khác, cập nhật đồng thời `.env` và map `$partner_portal_host` trong `docker/nginx/conf.d/default.conf`, rồi build/recreate app và nginx.

## Test ở dev

Thêm vào file hosts của Windows (`C:\Windows\System32\drivers\etc\hosts`, sửa với quyền Administrator):

```text
127.0.0.1 files.pms-uvi.test
127.0.0.1 share.pms-uvi.test
```

Cấu hình `.env` dev:

```dotenv
APP_URL=http://files.pms-uvi.test:8111
PARTNER_SHARE_URL=http://share.pms-uvi.test:8111
PARTNER_SHARE_HOST=share.pms-uvi.test
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=false
```

Với compose development:

```powershell
docker compose up -d --build app webserver reverb office-access
docker compose exec app php artisan config:clear
docker compose exec app php artisan migrate --force
```

Build/copy frontend theo quy trình dev hiện tại. Nếu đang dùng compose production để test local, dùng lệnh build/up production bên trên sau khi đổi `.env` để cache và asset đi cùng image.

Mở `http://files.pms-uvi.test:8111`, đăng nhập và tạo link từ một file thử nghiệm. Mở link `http://share.pms-uvi.test:8111/s/...` bằng cửa sổ ẩn danh:

1. Chưa đăng nhập: chỉ hiện form username/password, không hiện tên file.
2. Nhập đúng: xem được file; quyền sửa và tải đúng với cấu hình.
3. Mở `/`, `/login`, `/my-files`, `/work`, `/storage/...` trên share: không truy cập được giao diện hoặc dữ liệu nội bộ.
4. Thu hồi link hoặc đổi mật khẩu: phiên cũ không tải/lưu được; mở lại phải đăng nhập theo quyền mới.
5. Với Office, chỉnh nội dung, lưu và mở file gốc trên site nội bộ để đối chiếu.
6. Mở cùng file trên site nội bộ và hai cửa sổ đối tác. Kiểm tra sửa từ mỗi bên xuất hiện trên bên còn lại mà không tải lại trang. Thu hồi một link: người đó bị ngắt, những người còn quyền tiếp tục sửa/lưu. Ctrl+S giữ nguyên key; đóng tất cả editor và đợi lưu cuối phiên rồi mở lại sẽ dùng key mới.

Không cần Cloudflare hoặc DNS công cộng để test hai hostname local này.
