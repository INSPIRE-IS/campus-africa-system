<?php

namespace App\Services;

use Illuminate\Support\Str;
use PDO;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

class JorissenReviewWorkbook
{
    // Keep the 21 manual cases on a separate sheet from unapproved rental proposals.
    public function export(PDO $pdo, array $manual, array $rows): string
    {
        $ids = implode(',', array_map('intval', array_merge(array_keys($manual), array_column($rows, 'bid'))));
        $records = $pdo->query("SELECT b.id, s.studentNo, s.studentType, p.deposit, p.monthly_rental
            FROM bookings_data b JOIN students_info s ON s.bookingId=b.id AND s.userUid=b.userId AND s.year=b.year
            JOIN booking_payments p ON p.bookingId=b.id AND p.deleted_at IS NULL
            WHERE b.id IN ($ids) AND b.year=2027 AND b.property=2 AND b.deleted_at IS NULL
              AND s.deleted_at IS NULL AND COALESCE(b.cancelled,0)=0 AND s.rob_60_cancelled=0
              AND TRIM(s.studentNo)<>'' ORDER BY b.id")->fetchAll(PDO::FETCH_OBJ);
        $index = array_column($records, null, 'id');
        if (count($records) !== 48 || count($index) !== 48 || count(array_unique(array_column($records, 'studentNo'))) !== 48) {
            throw new RuntimeException('Manual review list changed or duplicate student numbers. Reconcile before sharing.');
        }

        $checks = [];
        foreach ($manual as $id => $reason) {
            $r = $index[$id];
            if (strpos($reason, 'deposit') !== false) {
                $reason = $r->studentType.': deposit on file R'.number_format($r->deposit).'. '.$reason;
            } elseif (strpos($reason, 'rent') !== false) {
                $reason .= ' Saved rent: R'.number_format($r->monthly_rental).' per month.';
            }
            $checks[] = [$r->studentNo, 'Check fees', $reason];
        }
        $proposal = [];
        foreach ($rows as $row) {
            $proposal[] = [$index[$row->bid]->studentNo, ($row->rt - 4).' bedroom single',
                'R'.number_format($row->rent), 'R'.number_format($row->target)];
        }

        $book = new Spreadsheet();
        $this->sheet($book->getActiveSheet(), 'Manual checks - 21',
            ['Student number', 'Reason', 'Details'], [23, 20, 78], $checks);
        $this->sheet($book->createSheet(), 'For approval only - 27',
            ['Student number', 'Room type', 'Current monthly rent', 'Proposed monthly rent'], [23, 26, 26, 27], $proposal);
        $book->setActiveSheetIndex(0);
        $dir = storage_path('app/private/pricing-review');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create private directory.');
        }
        $path = $dir.'/49-Jorissen-2027-'.now()->format('Ymd-His').'-'.Str::random(8).'.xlsx';
        $tmp = tempnam($dir, 'review-');
        try {
            if (!$tmp || !chmod($tmp, 0600)) {
                throw new RuntimeException('Cannot secure workbook.');
            }
            (new Xlsx($book))->save($tmp);
            if (!rename($tmp, $path)) {
                throw new RuntimeException('Cannot save workbook.');
            }
            return $path;
        } finally {
            $book->disconnectWorksheets();
            if ($tmp && is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    private function sheet($sheet, string $title, array $headers, array $widths, array $rows): void
    {
        $sheet->setTitle($title);
        $end = count($rows) + 1;
        $last = count($headers) === 3 ? 'C' : 'D';
        foreach ($widths as $k => $width) {
            $sheet->getColumnDimensionByColumn($k + 1)->setWidth($width);
        }
        foreach (array_merge([$headers], $rows) as $n => $row) {
            foreach ($row as $k => $value) {
                $sheet->setCellValueExplicitByColumnAndRow($k + 1, $n + 1, (string) $value, 's');
            }
            $sheet->getRowDimension($n + 1)->setRowHeight($n && $last === 'C' ? 44 : 24);
        }
        $sheet->getStyle("A1:$last$end")->getAlignment()->setVertical('center')->setWrapText(true);
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle("A1:{$last}1")->getFill()->setFillType('solid')->getStartColor()->setRGB('1C4056');
        $sheet->setAutoFilter("A1:$last$end")->freezePane('A2');
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(1);
    }
}
