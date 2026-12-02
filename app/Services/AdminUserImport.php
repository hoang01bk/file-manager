<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;
use ZipArchive;

class AdminUserImport
{
    public function read(string $path): array
    {
        $this->checkArchive($path);
        $reader = new Reader;
        try {
            $reader->open($path);

            return $this->readFirstSheet($reader);
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'Không đọc được file Excel.']);
        } finally {
            $reader->close();
        }
    }

    private function checkArchive(string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw ValidationException::withMessages(['file' => 'File XLSX không hợp lệ.']);
        }
        try {
            $bytes = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $bytes += $zip->statIndex($index)['size'];
                if ($bytes > 32 * 1024 * 1024) {
                    throw ValidationException::withMessages(['file' => 'Nội dung Excel sau khi giải nén vượt 32 MB.']);
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function readFirstSheet(Reader $reader): array
    {
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $columns = null;
            foreach ($sheet->getRowIterator() as $line => $row) {
                $cells = $row->toArray();
                if ($columns === null) {
                    $headers = array_map(fn ($value) => is_string($value) ? strtolower(trim($value)) : '', $cells);
                    $columns = array_intersect_key(array_flip($headers), array_flip(['usercode', 'username', 'password']));
                    if (count($columns) !== 3) {
                        throw ValidationException::withMessages(['file' => 'Cần đủ cột UserCode, UserName, Password ở dòng đầu.']);
                    }

                    continue;
                }
                if (count($rows) >= 500) {
                    throw ValidationException::withMessages(['file' => 'Mỗi lần import tối đa 500 dòng.']);
                }
                $code = $cells[$columns['usercode']] ?? '';
                $name = $cells[$columns['username']] ?? '';
                $password = $cells[$columns['password']] ?? '';
                $rows[] = [
                    'line' => $line,
                    'employee_code' => is_string($code) || is_int($code) ? trim((string) $code) : '',
                    'name' => is_string($name) ? trim($name) : '',
                    'password' => is_string($password) || is_int($password) ? (string) $password : '',
                ];
            }
            break;
        }

        if (! $rows) {
            throw ValidationException::withMessages(['file' => 'File Excel chưa có dữ liệu nhân viên.']);
        }

        $codes = User::whereIn('employee_code', array_column($rows, 'employee_code'))->pluck('employee_code')->flip()->all();
        foreach ($rows as &$row) {
            $code = $row['employee_code'];
            $row['status'] = match (true) {
                $code === '' || mb_strlen($code) > 80 || str_contains($code, "\0") => 'Mã nhân viên không hợp lệ',
                $row['name'] === '' || mb_strlen($row['name']) > 255 || str_contains($row['name'], "\0") => 'Tên nhân viên không hợp lệ',
                ! self::validPassword($row['password']) => 'Mật khẩu cần từ 8 ký tự và tối đa 72 byte',
                isset($codes[$code]) => 'Trùng mã nhân viên',
                default => 'ready',
            };
            if ($row['status'] === 'ready') {
                $codes[$code] = true;
            }
        }
        unset($row);

        return $rows;
    }

    public static function validPassword(string $password): bool
    {
        return mb_strlen($password) >= 8 && strlen($password) <= 72 && ! str_contains($password, "\0");
    }
}
