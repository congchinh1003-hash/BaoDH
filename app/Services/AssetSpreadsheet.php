<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\User;
use DateTimeImmutable;
use DomainException;
use SimpleXMLElement;
use ZipArchive;

final class AssetSpreadsheet
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_ROWS = 1000;
    private const HEADER_ROW = 3;
    private const COLUMNS = [
        'asset_code' => ['Mã tài sản *', 23, 'input-text'],
        'name' => ['Tên thiết bị *', 36],
        'category_code' => ['Mã loại thiết bị *', 25, 'input-text'],
        'manufacturer' => ['Hãng sản xuất', 24],
        'model' => ['Model', 22, 'input-text'],
        'serial_number' => ['Số serial', 25, 'input-text'],
        'purchase_date' => ['Ngày mua', 18],
        'warranty_expire' => ['Hết hạn bảo hành', 22],
        'status' => ['Mã trạng thái', 22],
        'department' => ['Phòng ban', 24],
        'location' => ['Vị trí', 24],
        'email' => ['Email người sử dụng', 35],
        'specifications' => ['Cấu hình', 35],
        'notes' => ['Ghi chú', 35],
    ];

    public static function downloadTemplate(): void
    {
        $columns = [];
        foreach (self::COLUMNS as $column) {
            $columns[$column[0]] = [$column[1], $column[2] ?? 'text'];
        }
        ExcelExport::download('mau_nhap_tai_san.xlsx', 'Tài sản', 'Mẫu nhập tài sản CNTT', $columns, [], 0,
            'Nhập từ dòng 4. Các cột có dấu * là bắt buộc. Ngày nhập theo dd/mm/yyyy hoặc yyyy-mm-dd.');
    }

    public static function read(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new DomainException('Tệp không phải là bảng tính Excel .xlsx hợp lệ.');
        }

        try {
            $workbook = self::xml($zip, 'xl/workbook.xml');
            $sheet = $workbook->sheets->sheet[0] ?? null;
            $sheetId = (string)($sheet?->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '');
            $sheetPath = null;
            foreach (self::xml($zip, 'xl/_rels/workbook.xml.rels')->Relationship as $relation) {
                if ((string)$relation['Id'] === $sheetId && str_ends_with((string)$relation['Type'], '/worksheet')) {
                    $target = (string)$relation['Target'];
                    $sheetPath = str_starts_with($target, '/') ? substr($target, 1) : 'xl/' . $target;
                    break;
                }
            }
            if (!$sheetPath || !preg_match('~^xl/worksheets/[A-Za-z0-9_.-]+\.xml$~D', $sheetPath)) {
                throw new DomainException('Không tìm thấy trang tính đầu tiên trong tệp Excel.');
            }

            $strings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                foreach (self::xml($zip, 'xl/sharedStrings.xml')->si as $string) {
                    $strings[] = self::text($string);
                }
            }
            $date1904 = in_array((string)($workbook->workbookPr['date1904'] ?? ''), ['1', 'true'], true);
            $worksheet = self::xml($zip, $sheetPath);
            $expected = array_column(self::COLUMNS, 0);
            $rows = [];
            $emptyRow = array_fill(0, count($expected), '');
            $matchedHeader = false;
            foreach ($worksheet->sheetData->row ?? [] as $row) {
                $number = (int)$row['r'];
                if ($number < self::HEADER_ROW) {
                    continue;
                }
                $values = $emptyRow;
                foreach ($row->c as $cell) {
                    $reference = (string)$cell['r'];
                    if (!preg_match('/^([A-Z])[0-9]+$/D', $reference, $match)) {
                        continue;
                    }
                    $index = ord($match[1]) - ord('A');
                    if ($index < count($values)) {
                        $values[$index] = trim(self::cell($cell, $strings, $number));
                    }
                }
                if ($number === self::HEADER_ROW) {
                    $matchedHeader = $values === $expected;
                    continue;
                }
                if (!$matchedHeader) {
                    break;
                }
                if ($values === $emptyRow) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw new DomainException('Mỗi tệp chỉ được nhập tối đa 1.000 tài sản.');
                }
                $rows[$number] = array_combine(array_keys(self::COLUMNS), $values);
            }
            if (!$matchedHeader || !$rows) {
                throw new DomainException($matchedHeader ? 'Tệp chưa có dữ liệu từ dòng 4.' : 'Tiêu đề dòng 3 không khớp. Hãy tải lại mẫu và giữ nguyên thứ tự các cột.');
            }
            foreach ($rows as $number => &$row) {
                $row['purchase_date'] = self::date($row['purchase_date'], $date1904, $number, 'Ngày mua');
                $row['warranty_expire'] = self::date($row['warranty_expire'], $date1904, $number, 'Hết hạn bảo hành');
            }
            unset($row);
            return $rows;
        } finally {
            $zip->close();
        }
    }

    public static function validate(array $row, array $categoryIds, User $users): array
    {
        $categoryId = $categoryIds[mb_strtoupper($row['category_code'])] ?? null;
        if ($row['asset_code'] === '' || $row['name'] === '' || !$categoryId) {
            throw new DomainException('Cần mã tài sản, tên thiết bị và mã loại thiết bị đang hoạt động.');
        }
        foreach (['asset_code' => 50, 'name' => 150, 'manufacturer' => 100, 'model' => 100,
            'serial_number' => 100, 'department' => 100, 'location' => 150] as $key => $limit) {
            if (mb_strlen($row[$key]) > $limit) {
                throw new DomainException(self::COLUMNS[$key][0] . " vượt quá {$limit} ký tự.");
            }
        }
        foreach (['specifications', 'notes'] as $key) {
            if (strlen($row[$key]) > 65535) {
                throw new DomainException(self::COLUMNS[$key][0] . ' vượt quá độ dài cho phép.');
            }
        }

        $user = $row['email'] !== '' ? $users->findByEmail($row['email']) : null;
        if ($row['email'] !== '' && empty($user['is_active'])) {
            throw new DomainException('Email người sử dụng phải thuộc tài khoản đang hoạt động.');
        }
        $status = strtoupper($row['status']);
        if ($status === '') {
            $status = $user ? 'IN_USE' : 'IN_STOCK';
        }
        if (!isset(Asset::STATUS_LABELS[$status])) {
            throw new DomainException('Mã trạng thái không hợp lệ.');
        }
        if (($status === 'IN_USE') !== (bool)$user) {
            throw new DomainException('Trạng thái IN_USE yêu cầu email người sử dụng. Với các trạng thái khác, hãy để trống email.');
        }

        return array_replace($row, ['category_id' => $categoryId, 'current_user_id' => $user['id'] ?? null, 'status' => $status]);
    }

    private static function xml(ZipArchive $zip, string $path): SimpleXMLElement
    {
        $limit = 4 * 1024 * 1024;
        $entry = $zip->statName($path);
        if (!$entry || $entry['size'] > $limit) {
            throw new DomainException('Cấu trúc tệp Excel không hợp lệ hoặc dữ liệu quá lớn.');
        }
        $contents = $zip->getFromName($path, $limit + 1);
        $xml = $contents !== false && strlen($contents) <= $limit && !str_contains($contents, "\0")
            && stripos($contents, '<!DOCTYPE') === false
            ? simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            : false;
        if ($xml === false) {
            throw new DomainException('Không đọc được nội dung tệp Excel.');
        }
        return $xml;
    }

    private static function text(SimpleXMLElement $node): string
    {
        $text = (string)$node->t;
        foreach ($node->r as $run) {
            $text .= (string)$run->t;
        }
        return $text;
    }

    private static function cell(SimpleXMLElement $cell, array $strings, int $row): string
    {
        if (isset($cell->f) || (string)$cell['t'] === 'e') {
            throw new DomainException("Dòng {$row}: hãy thay ô công thức hoặc ô lỗi bằng giá trị.");
        }
        $value = (string)$cell->v;
        return match ((string)$cell['t']) {
            's' => $strings[$value] ?? throw new DomainException("Dòng {$row}: không đọc được chuỗi trong tệp."),
            'inlineStr' => isset($cell->is) ? self::text($cell->is) : '',
            default => $value,
        };
    }

    private static function date(string $value, bool $date1904, int $row, string $label): ?string
    {
        if ($value === '') {
            return null;
        }
        if (is_numeric($value) && (float)$value >= ($date1904 ? 0 : 1) && (float)$value < 2958466) {
            $days = (int)$value;
            if ($date1904 || $days !== 60) {
                $epoch = $date1904 ? '1904-01-01' : ($days < 60 ? '1899-12-31' : '1899-12-30');
                $date = (new DateTimeImmutable($epoch, new \DateTimeZone('UTC')))->modify("+{$days} days")->format('Y-m-d');
                if (strlen($date) === 10) {
                    return $date;
                }
            }
        }
        foreach (['Y-m-d', 'd/m/Y', 'j/n/Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
            if ($date && $date->format($format) === $value && $date->format('Y') >= '1000') {
                return $date->format('Y-m-d');
            }
        }
        throw new DomainException("Dòng {$row}: {$label} không hợp lệ. Dùng dd/mm/yyyy hoặc yyyy-mm-dd.");
    }
}
