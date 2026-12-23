function dashboardRouteName(can) {
    if (can?.superAdmin) {
        return "admin.super-admin-dashboard.index";
    }

    if (can?.seniorAdmin) {
        return "admin.senior-admin-dashboard.index";
    }

    return "admin.dashboard";
}

export function buildAdminNavigation(page) {
    const can = page.props.auth?.can ?? {};
    const pendingLeaveCount = Number(page.props.notifications?.leave_pending_hr || 0);
    const leaveRequestEnabled = Boolean(page.props.notifications?.leave_request_enabled);
    const dashboard = {
        key: "dashboard",
        label: "Dashboard",
        icon: "pi pi-home",
        routeName: dashboardRouteName(can),
        activeRouteNames: [
            "admin.dashboard",
            "admin.senior-admin-dashboard.index",
            "admin.super-admin-dashboard.index",
        ],
    };
    const employeeItems = [];
    const payrollItems = [];
    const administrationItems = [];

    if (can.managePayroll) {
        employeeItems.push(
            {
                label: "Karyawan",
                routeName: "admin.employees.index",
                routePattern: "admin.employees.*",
                icon: "pi pi-users",
            },
            {
                label: "Pelamar",
                routeName: "admin.applicants.index",
                routePattern: "admin.applicants.*",
                icon: "pi pi-id-card",
            },
            {
                label: "Libur Nasional",
                routeName: "admin.holidays.index",
                routePattern: "admin.holidays.*",
                icon: "pi pi-calendar",
            },
            {
                label: "Cuti & Izin",
                routeName: "admin.leave-requests.index",
                icon: "pi pi-calendar-plus",
            },
            {
                label: "Bonus & Potongan",
                routeName: "admin.payroll-adjustments.index",
                routePattern: "admin.payroll-adjustments.*",
                icon: "pi pi-percentage",
            },
        );
        administrationItems.push({
            label: "Pengaturan",
            routeName: "admin.settings.index",
            icon: "pi pi-cog",
        });
    }

    if (can.accessPayroll) {
        payrollItems.push({
            label: "Payroll",
            routeName: "admin.payroll.index",
            routePattern: "admin.payroll.*",
            icon: "pi pi-wallet",
        });
    }

    if (can.accessPayrollHistory) {
        payrollItems.push({
            label: "Payroll Historis",
            routeName: "admin.payroll-history.index",
            routePattern: "admin.payroll-history.*",
            icon: "pi pi-history",
        });
    }

    if (can.payrollReports) {
        payrollItems.push({
            label: "Laporan",
            routeName: "admin.reports.index",
            icon: "pi pi-chart-bar",
        });
    }

    if (can.manageUsers) {
        administrationItems.push({
            label: "Pengguna",
            routeName: "admin.users.index",
            icon: "pi pi-user-edit",
        });
    }

    administrationItems.push({
        label: "Panduan",
        routeName: "admin.guide.index",
        icon: "pi pi-book",
    });

    return [
        dashboard,
        employeeItems.length ? {
            key: "employees",
            label: "Kepegawaian",
            icon: "pi pi-users",
            children: employeeItems,
        } : null,
        can.managePayroll && leaveRequestEnabled ? {
            key: "leave-approvals",
            label: "Approval Cuti",
            icon: "pi pi-bell",
            routeName: "admin.leave-requests.pending",
            hasNotification: pendingLeaveCount > 0,
            notificationCount: pendingLeaveCount,
        } : null,
        can.managePayroll ? {
            key: "attendance",
            label: "Attendance",
            icon: "pi pi-clock",
            routeName: "admin.attendance.index",
        } : null,
        payrollItems.length ? {
            key: "payroll",
            label: "Payroll",
            icon: "pi pi-wallet",
            children: payrollItems,
        } : null,
        {
            key: "administration",
            label: "Administrasi",
            icon: "pi pi-cog",
            children: administrationItems,
        },
        can.developer ? {
            key: "developer",
            label: "Developer",
            icon: "pi pi-code",
            routeName: "admin.developer-settings.index",
        } : null,
    ].filter(Boolean);
}

export function isAdminNavigationActive(item) {
    if (item.children?.length) {
        return item.children.some(isAdminNavigationActive);
    }

    const routePatterns = item.activeRouteNames ?? [item.routePattern || item.routeName];

    return routePatterns.some((routePattern) => route().current(routePattern));
}
