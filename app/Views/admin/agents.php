<?php
use App\Core\Response;
use App\Core\Session;

$baseUrl = Response::baseUrl();
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3">
    <div>
        <h3 class="fw-bold">Quản lý Agent người dùng</h3>
        <p class="text-muted mb-0">Gỡ đăng ký để thu hồi quyền truy cập, kết thúc phiên hỗ trợ và cho phép thiết lập lại Agent.</p>
    </div>
    <a href="<?= $baseUrl ?>/admin/users" class="btn btn-outline-secondary">Quản lý người dùng</a>
</div>
<div class="card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th scope="col">Thiết bị</th>
                    <th scope="col">Người dùng</th>
                    <th scope="col">Trạng thái</th>
                    <th scope="col">Liên hệ gần nhất</th>
                    <th scope="col" class="text-end">Thao tác</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$devices): ?>
                    <tr><td colspan="5" class="text-center text-muted py-4">Chưa có Agent đang đăng ký.</td></tr>
                <?php endif; ?>
                <?php foreach ($devices as $device): ?>
                    <tr>
                        <td class="fw-semibold"><?= htmlspecialchars($device['name']) ?> <span class="text-muted">#<?= (int)$device['id'] ?></span></td>
                        <td>
                            <?= htmlspecialchars($device['full_name'] ?? ('Tài khoản #' . $device['client_id'])) ?>
                            <?php if ($device['email']): ?><div class="text-muted small"><?= htmlspecialchars($device['email']) ?></div><?php endif; ?>
                        </td>
                        <td><?= $device['enrolled'] ? 'Đã đăng ký' : 'Chờ cài đặt' ?></td>
                        <td><?= $device['last_seen'] ? htmlspecialchars($device['last_seen']) . ' UTC' : '—' ?></td>
                        <td class="text-end">
                            <form method="post" action="<?= $baseUrl ?>/admin/agents/<?= (int)$device['id'] ?>/reset"
                                  onsubmit="return confirm('Gỡ đăng ký Agent này? Người dùng cần tải và chạy bộ cài mới để kết nối lại.');">
                                <input type="hidden" name="_csrf_token" value="<?= Session::csrfToken() ?>">
                                <input type="hidden" name="client_id" value="<?= (int)$device['client_id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger text-nowrap">Gỡ đăng ký</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
