<?php
declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateInterval;

class CleaningServiceCalculator
{
    private ?array $config = null;

    public function __construct(
        private HolidayService         $holidayService,
        private PeriodService          $periodService,
        private ScheduleSettingService $settingService
    ) {}

    private function loadConfig(): array
    {
        if ($this->config === null) {
            $this->config = $this->settingService->getValue('cleaning_service.sequence', [
                'reference_date' => '2026-07-27',
                'sequence'       => [
                    ['employee_id' => 0, 'days' => 2],
                    ['employee_id' => 0, 'days' => 2],
                ],
            ]);
        }
        return $this->config;
    }

    /**
     * WORKING-DAY SEQUENCE.
     * Sundays & holidays are not working days and do NOT advance the sequence counter.
     */
    public function getAssignedEmployeeId(DateTimeImmutable $date): int
    {
        if ($this->holidayService->isNonWorkingDay($date)) {
            return 0;
        }

        $config      = $this->loadConfig();
        $refDate     = new DateTimeImmutable($config['reference_date'] ?? '2026-07-27');
        $startOffset = max(0, (int) ($config['start_offset'] ?? 0));
        $sequence    = $config['sequence'] ?? [];

        $cycleLength = array_sum(array_column($sequence, 'days'));
        if ($cycleLength === 0) return 0;

        $this->holidayService->ensureRange($refDate, $date);

        $diffWorkingDays = $this->signedWorkingDaysDiff($refDate, $date);
        $posInCycle = (($startOffset + $diffWorkingDays) % $cycleLength + $cycleLength) % $cycleLength;

        $cumulative = 0;
        foreach ($sequence as $slot) {
            $cumulative += $slot['days'];
            if ($posInCycle < $cumulative) {
                return (int) $slot['employee_id'];
            }
        }

        return (int) ($sequence[0]['employee_id'] ?? 0);
    }

    /**
     * Signed working-day offset relative to $refDate.
     * On $refDate (when working), returns 0.
     * For $date > $refDate, counts working days in ($refDate, $date] (or minus 1 if $refDate is non-working).
     * For $date < $refDate, counts negative working days in [$date, $refDate).
     */
    private function signedWorkingDaysDiff(DateTimeImmutable $refDate, DateTimeImmutable $date): int
    {
        $oneDay = new DateInterval('P1D');

        if ($date >= $refDate) {
            $count = 0;
            $current = $refDate;
            while ($current <= $date) {
                if (!$this->holidayService->isNonWorkingDay($current)) {
                    $count++;
                }
                $current = $current->add($oneDay);
            }
            return max(0, $count - 1);
        }

        $count = 0;
        $current = $date;
        while ($current < $refDate) {
            if (!$this->holidayService->isNonWorkingDay($current)) {
                $count++;
            }
            $current = $current->add($oneDay);
        }
        return -$count;
    }

    public function getDailySchedule(array $employee, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $dates = $this->periodService->getAllDates($start, $end);
        $empId = (int) $employee['id'];
        $schedule = [];

        foreach ($dates as $date) {
            if ($this->holidayService->isSunday($date)) {
                $schedule[] = [
                    'date'        => $date->format('Y-m-d'),
                    'should_work' => false,
                    'reason'      => 'Hari Minggu',
                    'assigned_to' => 0,
                    'is_my_turn'  => false,
                    'shift'       => null,
                ];
                continue;
            }

            if ($this->holidayService->isHoliday($date)) {
                $hol = $this->holidayService->getHoliday($date);
                $schedule[] = [
                    'date'        => $date->format('Y-m-d'),
                    'should_work' => false,
                    'reason'      => 'Libur Nasional (' . ($hol['name'] ?? 'Libur') . ')',
                    'assigned_to' => 0,
                    'is_my_turn'  => false,
                    'shift'       => null,
                ];
                continue;
            }

            $assignedId = $this->getAssignedEmployeeId($date);
            $isMyTurn = ($assignedId === $empId);

            $schedule[] = [
                'date'        => $date->format('Y-m-d'),
                'should_work' => $isMyTurn,
                'reason'      => $isMyTurn ? 'Giliran Kerja' : 'Giliran Karyawan Lain',
                'assigned_to' => $assignedId,
                'is_my_turn'  => $isMyTurn,
                'shift'       => null,
            ];
        }

        return $schedule;
    }
}
