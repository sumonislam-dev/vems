import { ServerSideDataTable } from '@/base-components/base-data-table';
import { PageHeader } from '@/base-components/page-header';
import { confirmDelete } from '@/components/confirm-dialog';
import { DriverAssignVehicleDialog } from '@/components/driver-assign-vehicle-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppSidebarLayout from '@/layouts/app/app-sidebar-layout';
import { useCan } from '@/lib/permissions';
import { formatDate } from '@/lib/utils';
import { BreadcrumbItem, ColumnFilter, DataTableColumn } from '@/types';
import { Head, router } from '@inertiajs/react';
import { AlertTriangle, Car, CheckCircle, Download, Edit, Eye, Mail, Phone, Plus, Trash2, Upload, User } from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';

interface User {
    id: number;
    name: string;
    email: string;
    username: string;
    user_type: string;
    department: { name: string } | null;
    zone: { name: string } | null;
    access_zones: Array<{ id: number; name: string }>;
    status: string;
    area: string | null;
    roles: Array<{ name: string }>;
    vehicle: { id: number; registration_number: string; brand: string; model: string; vehicle_type: string } | null;
    vendor: { id: number; name: string; status: string } | null;
    is_driver: boolean;
    driver_status: string | null;
    blood_group: string | null;
    phone: string | null;
    driving_license_no: string | null;
    license_class: string | null;
    license_expiry_date: string | null;
    license_status: 'not_provided' | 'expired' | 'expiring_soon' | 'valid';
    created_at: string;
}

interface PaginatedUsers {
    data: User[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

interface UsersPageProps {
    users: PaginatedUsers;
    filterOptions: {
        statuses?: string[];
        driver_statuses?: string[];
        roles?: string[];
        departments?: Array<{ id: number; name: string }>;
        zones?: Array<{ id: number; name: string }>;
        blood_groups?: string[];
        vendors?: Array<{ id: number; name: string }>;
    };
    stats: {
        total?: number;
        active?: number;
        available?: number;
        on_trip?: number;
        drivers?: number;
        inactive?: number;
    };
    queryParams: {
        search?: string;
        sort?: string;
        direction?: 'asc' | 'desc';
        filters?: Record<string, string | string[]>;
        per_page?: number;
    };
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Drivers', href: '/drivers' },
];

export default function DriversIndex({ users, filterOptions = {}, stats = {}, queryParams = {} }: UsersPageProps) {
    const can = useCan();
    const canAssignVehicles = can('assign-vehicles');
    const canEditDrivers = can('edit-drivers');
    const canDeleteDrivers = can('delete-drivers');

    const [selectedIds, setSelectedIds] = useState<(string | number)[]>([]);
    const [bulkStatusOpen, setBulkStatusOpen] = useState(false);
    const [bulkStatusProcessing, setBulkStatusProcessing] = useState(false);
    const [bulkDriverStatus, setBulkDriverStatus] = useState('available');
    const [importOpen, setImportOpen] = useState(false);
    const [importFile, setImportFile] = useState<File | null>(null);
    const [importProcessing, setImportProcessing] = useState(false);

    // Every server round trip (page/filter/sort change, or a successful bulk
    // status update reloading this page) hands us a fresh `users` object, so
    // any selection from before that trip no longer applies.
    useEffect(() => {
        setSelectedIds([]);
    }, [users]);

    const getDriverRowId = useCallback((row: User) => row.id, []);

    const submitBulkStatus = () => {
        router.post(
            route('drivers.bulk-status'),
            { driver_ids: selectedIds, driver_status: bulkDriverStatus },
            {
                preserveScroll: true,
                onStart: () => setBulkStatusProcessing(true),
                onFinish: () => setBulkStatusProcessing(false),
                onSuccess: () => setBulkStatusOpen(false),
            },
        );
    };

    const submitImport = () => {
        if (!importFile) {
            return;
        }

        const formData = new FormData();
        formData.append('file', importFile);

        router.post(route('drivers.import'), formData, {
            forceFormData: true,
            preserveScroll: true,
            onStart: () => setImportProcessing(true),
            onFinish: () => setImportProcessing(false),
            onSuccess: () => {
                setImportOpen(false);
                setImportFile(null);
            },
        });
    };

    const [assignVehicleDriver, setAssignVehicleDriver] = useState<User | null>(null);

    const handleRowClick = (user: User) => {
        router.visit(route('drivers.show', user.id));
    };

    // Define table columns
    const columns: DataTableColumn<User>[] = useMemo(
        () => [
            {
                key: 'username',
                label: 'User',
                sortable: true,
                render: (value, user) => (
                    <div className="flex items-center gap-3">
                        <div className="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-full bg-gray-100">
                            <User className="h-4 w-4 text-gray-600" />
                        </div>
                        <div className="min-w-0 flex-1">
                            <div className="text-sm font-medium text-gray-900">@{value}</div>
                            <div className="flex items-center gap-1 text-xs text-gray-500">
                                <Mail className="h-3 w-3" />
                                {user.email}
                            </div>
                        </div>
                    </div>
                ),
            },
            {
                key: 'vehicle',
                label: 'Vehicle No.',
                sortable: false,
                render: (value) =>
                    value ? (
                        <div className="flex flex-col gap-1">
                            <span className="flex items-center gap-1 font-mono text-sm font-medium">
                                <Car className="h-3 w-3 text-muted-foreground" />
                                {value.registration_number}
                            </span>
                            <span className="text-xs text-muted-foreground">
                                {value.brand} {value.model}
                            </span>
                            {value.vehicle_type && (
                                <Badge variant="secondary" className="w-fit text-xs capitalize">
                                    {value.vehicle_type.replace('_', ' ')}
                                </Badge>
                            )}
                        </div>
                    ) : (
                        <span className="text-sm text-muted-foreground">Unassigned</span>
                    ),
            },
            {
                key: 'name',
                label: 'Driver Name',
                sortable: true,
                render: (value, user) => (
                    <div className="flex flex-col">
                        <span className="text-sm font-medium text-gray-900">{value}</span>
                        {user.phone && (
                            <span className="flex items-center gap-1 text-xs text-gray-500">
                                <Phone className="h-3 w-3" />
                                {user.phone}
                            </span>
                        )}
                    </div>
                ),
            },
            {
                key: 'vendor',
                label: 'Service Provider',
                sortable: false,
                filterable: true,
                render: (value) =>
                    value ? (
                        <div className="flex flex-col">
                            <span className="text-sm font-medium">{value.name}</span>
                            <Badge variant={value.status === 'active' ? 'default' : 'secondary'} className="w-fit text-xs">
                                {value.status}
                            </Badge>
                        </div>
                    ) : (
                        <span className="text-sm text-muted-foreground">In-house</span>
                    ),
            },
            {
                key: 'zone',
                label: 'Zone',
                filterable: true,
                render: (value, row) => {
                    const zoneNames = row.access_zones?.length ? row.access_zones.map((z) => z.name).join(', ') : value?.name;
                    return <span className="text-sm">{zoneNames || 'No Zone'}</span>;
                },
            },
            {
                key: 'area',
                label: 'Area',
                sortable: true,
                render: (value) => <span className="text-sm text-muted-foreground">{value || '-'}</span>,
            },
            {
                key: 'status',
                label: 'Status',
                sortable: true,
                filterable: true,
                render: (value) => {
                    const variants = {
                        active: 'default',
                        inactive: 'secondary',
                        suspended: 'destructive',
                    } as const;

                    return <Badge variant={variants[value as keyof typeof variants]}>{value}</Badge>;
                },
            },
            {
                key: 'license_status' as keyof User,
                label: 'License',
                sortable: false,
                render: (_, row) => {
                    if (!row.driving_license_no) {
                        return <span className="text-sm text-muted-foreground">-</span>;
                    }

                    const variants: Record<string, 'default' | 'secondary' | 'destructive' | 'outline'> = {
                        valid: 'default',
                        expiring_soon: 'outline',
                        expired: 'destructive',
                        not_provided: 'secondary',
                    };

                    const labels: Record<string, string> = {
                        valid: 'Valid',
                        expiring_soon: 'Expiring Soon',
                        expired: 'Expired',
                        not_provided: 'No Expiry Set',
                    };

                    return (
                        <div className="flex flex-col gap-1">
                            <span className="font-mono text-xs">{row.driving_license_no}</span>
                            <Badge variant={variants[row.license_status]} className="w-fit gap-1 text-xs">
                                {row.license_status !== 'valid' && <AlertTriangle className="h-3 w-3" />}
                                {labels[row.license_status]}
                            </Badge>
                        </div>
                    );
                },
            },
            {
                key: 'blood_group',
                label: 'Blood Group',
                sortable: true,
                filterable: true,
                render: (value) => <span className="rounded bg-red-50 px-2 py-1 font-mono text-sm text-red-700">{value || 'N/A'}</span>,
            },
            {
                key: 'created_at',
                label: 'Joined',
                sortable: true,
                render: (value) => formatDate(value as string),
                className: 'text-muted-foreground',
            },
            {
                key: 'actions' as keyof User,
                label: 'Actions',
                render: (_, row) => (
                    <div className="flex items-center space-x-1">
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={(e) => {
                                e.stopPropagation();
                                router.visit(route('drivers.show', row.id));
                            }}
                            title="View driver"
                            className="cursor-pointer transition-all hover:scale-110 hover:bg-blue-50 hover:text-blue-600"
                        >
                            <Eye className="h-4 w-4" />
                        </Button>
                        {canEditDrivers && (
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={(e) => {
                                    e.stopPropagation();
                                    router.visit(route('drivers.edit', row.id));
                                }}
                                title="Edit driver"
                                className="cursor-pointer transition-all hover:scale-110 hover:bg-indigo-50 hover:text-indigo-600"
                            >
                                <Edit className="h-4 w-4" />
                            </Button>
                        )}
                        {canAssignVehicles && (
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={(e) => {
                                    e.stopPropagation();
                                    setAssignVehicleDriver(row);
                                }}
                                title="Assign vehicle"
                                className="cursor-pointer transition-all hover:scale-110 hover:bg-emerald-50 hover:text-emerald-600"
                            >
                                <Car className="h-4 w-4" />
                            </Button>
                        )}
                        {canDeleteDrivers && (
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={async (e) => {
                                    e.stopPropagation();
                                    if (await confirmDelete(`Are you sure you want to delete ${row.name}?`)) {
                                        router.delete(route('drivers.destroy', row.id), {
                                            preserveScroll: true,
                                        });
                                    }
                                }}
                                title="Delete driver"
                                className="cursor-pointer transition-all hover:scale-110 hover:bg-red-50 hover:text-red-600"
                            >
                                <Trash2 className="h-4 w-4" />
                            </Button>
                        )}
                    </div>
                ),
            },
        ],
        [canAssignVehicles, canEditDrivers, canDeleteDrivers],
    );

    // Define filters
    const filters: ColumnFilter[] = useMemo(
        () => [
            {
                key: 'driver_status',
                label: 'Driver Status',
                type: 'multiselect',
                options: (filterOptions.driver_statuses || []).map((status) => ({
                    label: status.charAt(0).toUpperCase() + status.slice(1).replace('_', ' '),
                    value: status,
                })),
            },
            {
                key: 'status',
                label: 'Status',
                type: 'multiselect',
                options: (filterOptions.statuses || []).map((status) => ({
                    label: status.charAt(0).toUpperCase() + status.slice(1),
                    value: status,
                })),
            },
            {
                key: 'department_id',
                label: 'Department',
                type: 'multiselect',
                options: (filterOptions.departments || []).map((dept) => ({
                    label: dept.name,
                    value: dept.id.toString(),
                })),
            },
            {
                key: 'zone_id',
                label: 'Zone',
                type: 'multiselect',
                options: (filterOptions.zones || []).map((zone) => ({
                    label: zone.name,
                    value: zone.id.toString(),
                })),
            },
            {
                key: 'roles',
                label: 'Roles',
                type: 'multiselect',
                options: (filterOptions.roles || []).map((role) => ({
                    label: role.charAt(0).toUpperCase() + role.slice(1),
                    value: role,
                })),
            },
            {
                key: 'blood_group',
                label: 'Blood Group',
                type: 'multiselect',
                options: (filterOptions.blood_groups || []).map((group) => ({
                    label: group,
                    value: group,
                })),
            },
            {
                key: 'vendor_id',
                label: 'Service Provider',
                type: 'multiselect',
                options: (filterOptions.vendors || []).map((vendor) => ({
                    label: vendor.name,
                    value: vendor.id.toString(),
                })),
            },
        ],
        [
            filterOptions.driver_statuses,
            filterOptions.statuses,
            filterOptions.departments,
            filterOptions.zones,
            filterOptions.roles,
            filterOptions.blood_groups,
            filterOptions.vendors,
        ],
    );

    return (
        <AppSidebarLayout breadcrumbs={breadcrumbs}>
            <Head title="Drivers" />

            <div className="space-y-6">
                <PageHeader
                    title="Drivers"
                    description="Manage drivers"
                    actions={[
                        {
                            label: 'Import Drivers',
                            variant: 'outline',
                            icon: <Upload className="mr-2 h-4 w-4" />,
                            onClick: () => setImportOpen(true),
                            permission: 'import-drivers',
                        },
                        {
                            label: 'Add Driver',
                            icon: <Plus className="mr-2 h-4 w-4" />,
                            href: route('drivers.create'),
                            permission: 'create-drivers',
                        },
                    ]}
                    stats={[
                        {
                            label: 'Total Drivers',
                            value: stats?.total || 0,
                        },
                        {
                            label: 'Active',
                            value: stats?.active || 0,
                        },
                        {
                            label: 'Available',
                            value: stats?.available || 0,
                        },
                        {
                            label: 'On Trip',
                            value: stats?.on_trip || 0,
                        },
                    ]}
                />

                {canEditDrivers && selectedIds.length > 0 && (
                    <div className="flex items-center justify-between rounded-lg border bg-muted/30 p-3">
                        <span className="text-sm font-medium">{selectedIds.length} driver(s) selected</span>
                        <div className="flex items-center gap-2">
                            <Button variant="outline" size="sm" onClick={() => setSelectedIds([])}>
                                Clear selection
                            </Button>
                            <Button size="sm" onClick={() => setBulkStatusOpen(true)}>
                                Change Driver Status
                            </Button>
                        </div>
                    </div>
                )}

                {/* Data Table */}
                {users ? (
                    <ServerSideDataTable
                        data={users}
                        columns={columns}
                        queryParams={queryParams}
                        filterOptions={filterOptions}
                        filters={filters}
                        searchPlaceholder="Search drivers by name, email, license number, or department..."
                        exportable={can('export-drivers')}
                        exportUrl="/drivers-export"
                        onRowClick={handleRowClick}
                        emptyMessage="No drivers found. Add your first driver to get started."
                        selectable={canEditDrivers ? () => true : undefined}
                        selectedIds={selectedIds}
                        onSelectionChange={canEditDrivers ? setSelectedIds : undefined}
                        getRowId={canEditDrivers ? getDriverRowId : undefined}
                        showSerialColumn
                    />
                ) : (
                    <div className="py-8 text-center">Loading drivers...</div>
                )}
            </div>

            <Dialog open={importOpen} onOpenChange={(open) => !open && setImportOpen(false)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Import Drivers</DialogTitle>
                        <DialogDescription>
                            Fill in the template and upload it. Required: name, personal phone, vendor, zone code, licence number, licence class and
                            licence expiry date (shaded in the template; its Instructions sheet explains every column). A licence number already on
                            file is skipped. Reset each driver&apos;s password from their profile before they sign in.
                        </DialogDescription>
                    </DialogHeader>

                    <a
                        href={route('drivers.import-template')}
                        className="inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:underline"
                        download
                    >
                        <Download className="h-4 w-4" />
                        Download template
                    </a>

                    <div>
                        <label htmlFor="drivers_import_file" className="mb-1 block text-sm font-medium">
                            File
                        </label>
                        <input
                            id="drivers_import_file"
                            name="file"
                            type="file"
                            accept=".csv,.txt,.xlsx,.xls"
                            className="block w-full rounded-md border border-input text-sm file:mr-2 file:border-0 file:bg-secondary file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-secondary-foreground hover:file:bg-secondary/80"
                            onChange={(e) => setImportFile(e.target.files?.[0] ?? null)}
                        />
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setImportOpen(false)} disabled={importProcessing}>
                            Cancel
                        </Button>
                        <Button type="button" onClick={submitImport} disabled={!importFile || importProcessing}>
                            {importProcessing ? 'Importing…' : 'Import'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={bulkStatusOpen} onOpenChange={(open) => !open && setBulkStatusOpen(false)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Change status for {selectedIds.length} driver(s)</DialogTitle>
                        <DialogDescription>This sets the driver status for every selected driver.</DialogDescription>
                    </DialogHeader>

                    <div className="space-y-2">
                        <Label htmlFor="bulk_driver_status">Driver Status</Label>
                        <Select value={bulkDriverStatus} onValueChange={setBulkDriverStatus}>
                            <SelectTrigger id="bulk_driver_status" className="w-full">
                                <SelectValue placeholder="Select a status" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="available">Available</SelectItem>
                                <SelectItem value="on_trip">On Trip</SelectItem>
                                <SelectItem value="on_leave">On Leave</SelectItem>
                                <SelectItem value="inactive">Inactive</SelectItem>
                                <SelectItem value="suspended">Suspended</SelectItem>
                            </SelectContent>
                        </Select>
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setBulkStatusOpen(false)} disabled={bulkStatusProcessing}>
                            Cancel
                        </Button>
                        <Button type="button" onClick={submitBulkStatus} disabled={bulkStatusProcessing}>
                            <CheckCircle className="mr-2 h-4 w-4" />
                            {bulkStatusProcessing ? 'Updating...' : `Update ${selectedIds.length} Driver(s)`}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {assignVehicleDriver && (
                <DriverAssignVehicleDialog key={assignVehicleDriver.id} driver={assignVehicleDriver} onClose={() => setAssignVehicleDriver(null)} />
            )}
        </AppSidebarLayout>
    );
}
