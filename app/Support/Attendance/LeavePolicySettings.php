<?php

namespace App\Support\Attendance;

use App\Enums\PayrollMethod;
use App\Models\Setting;

class LeavePolicySettings
{
    public const APPROVAL_DIRECT = 'direct_manager';

    public const APPROVAL_TWO_STEP = 'supervisor_then_manager';

    public const METHODS_MONTHLY = 'monthly';

    public const METHODS_MONTHLY_HOURLY = 'monthly_hourly';

    /**
     * @return array{employee_request_enabled: bool, approval_mode: string, payroll_methods: string}
     */
    public function values(): array
    {
        $values = Setting::values('leave');
        $approvalMode = (string) ($values['approval_mode'] ?? self::APPROVAL_DIRECT);
        $payrollMethods = (string) ($values['payroll_methods'] ?? self::METHODS_MONTHLY);

        return [
            'employee_request_enabled' => (bool) ($values['employee_request_enabled'] ?? false),
            'approval_mode' => in_array($approvalMode, [
                self::APPROVAL_DIRECT,
                self::APPROVAL_TWO_STEP,
            ], true) ? $approvalMode : self::APPROVAL_DIRECT,
            'payroll_methods' => in_array($payrollMethods, [
                self::METHODS_MONTHLY,
                self::METHODS_MONTHLY_HOURLY,
            ], true) ? $payrollMethods : self::METHODS_MONTHLY,
        ];
    }

    public function approvalMode(): string
    {
        return $this->values()['approval_mode'];
    }

    public function employeeRequestsEnabled(): bool
    {
        return $this->values()['employee_request_enabled'];
    }

    public function requiresSupervisor(): bool
    {
        return $this->approvalMode() === self::APPROVAL_TWO_STEP;
    }

    public function allowsPayrollMethod(PayrollMethod $method): bool
    {
        if ($method === PayrollMethod::Monthly) {
            return true;
        }

        return $this->values()['payroll_methods'] === self::METHODS_MONTHLY_HOURLY
            && $method === PayrollMethod::Hourly;
    }

    /**
     * @param  array{employee_request_enabled: bool, approval_mode: string, payroll_methods: string}  $values
     */
    public function update(array $values): void
    {
        Setting::putMany('leave', $values);
    }
}
