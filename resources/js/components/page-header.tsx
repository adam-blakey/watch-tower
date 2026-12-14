import { Link, router, usePage } from '@inertiajs/react';
import { ChevronDown, ChevronRight, Layers, Users } from 'lucide-react';
import type { ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { cn } from '@/lib/utils';
import type { SharedProps } from '@/types/inertia';

type Crumb = {
    label: string;
    href?: string;
};

type EndUser = { id: string; email: string | null; count: number };

type PageHeaderProps = {
    title: ReactNode;
    breadcrumbs?: Crumb[];
    /** The range this page shows; without it the range picker is disabled. */
    selectedRange?: string;
    onRangeChange?: (range: string) => void;
    /** Users to filter by; without it the user picker is disabled. */
    users?: EndUser[];
    /** Whether this page honours the health check filter. */
    healthChecks?: boolean;
    actions?: ReactNode;
};

const RANGES = ['15m', '1h', '24h', '7d', '14d', '30d'] as const;

export function PageHeader({
    title,
    breadcrumbs,
    selectedRange,
    onRangeChange,
    users,
    healthChecks = false,
    actions,
}: PageHeaderProps) {
    const project = usePage<SharedProps>().props.currentProject;

    return (
        <header className="border-b border-border bg-background px-6 py-4">
            {breadcrumbs ? (
                <nav className="mb-1 flex items-center gap-1 text-xs text-muted-foreground">
                    {breadcrumbs.map((crumb, i) => (
                        <span key={i} className="flex items-center gap-1">
                            {crumb.href ? (
                                <Link
                                    href={crumb.href}
                                    className="hover:text-foreground"
                                >
                                    {crumb.label}
                                </Link>
                            ) : (
                                <span>{crumb.label}</span>
                            )}
                            {i < breadcrumbs.length - 1 ? (
                                <ChevronRight className="h-3 w-3" />
                            ) : null}
                        </span>
                    ))}
                </nav>
            ) : null}

            <div className="flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-xl font-semibold tracking-tight">
                    {title}
                </h1>

                <div className="flex flex-wrap items-center gap-3">
                    {project ? (
                        <>
                            <EnvironmentPicker />
                            <RangeTabs
                                value={
                                    selectedRange ??
                                    project.filters.range ??
                                    '24h'
                                }
                                disabled={!selectedRange}
                                onChange={onRangeChange}
                            />
                            <HealthCheckToggle
                                checked={project.filters.exclude_health_checks}
                                disabled={!healthChecks}
                            />
                            <UserPicker
                                value={project.filters.user_id}
                                users={users}
                            />
                        </>
                    ) : null}
                    {actions ? (
                        <>
                            {project ? (
                                <Separator
                                    orientation="vertical"
                                    className="hidden h-6 sm:block"
                                />
                            ) : null}
                            {actions}
                        </>
                    ) : null}
                </div>
            </div>
        </header>
    );
}

/**
 * Visits the current page with the given filters; the server remembers them, so an empty value is sent
 * (rather than dropping the key) to clear one.
 */
function visitWithFilter(key: string, value: string | null) {
    const url = new URL(window.location.href);
    url.searchParams.set(key, value ?? '');
    url.searchParams.delete('page');
    router.visit(url.pathname + url.search, { preserveScroll: true });
}

function RangeTabs({
    value,
    disabled,
    onChange,
}: {
    value: string;
    disabled: boolean;
    onChange?: (range: string) => void;
}) {
    return (
        <Tabs
            value={value}
            onValueChange={(range) =>
                onChange ? onChange(range) : visitWithFilter('range', range)
            }
            title={disabled ? 'Not used on this page' : undefined}
        >
            <TabsList className="h-8">
                {RANGES.map((range) => (
                    <TabsTrigger
                        key={range}
                        value={range}
                        disabled={disabled}
                        className="px-2.5"
                    >
                        {range}
                    </TabsTrigger>
                ))}
            </TabsList>
        </Tabs>
    );
}

function HealthCheckToggle({
    checked,
    disabled,
}: {
    checked: boolean;
    disabled: boolean;
}) {
    return (
        <label
            className={cn(
                'flex items-center gap-1.5 text-xs text-muted-foreground',
                disabled ? 'cursor-not-allowed opacity-50' : 'cursor-pointer',
            )}
            title={disabled ? 'Not used on this page' : undefined}
        >
            <Checkbox
                checked={checked}
                disabled={disabled}
                onChange={(e) =>
                    visitWithFilter(
                        'exclude_health_checks',
                        e.target.checked ? '1' : null,
                    )
                }
            />
            Exclude health checks
        </label>
    );
}

function UserPicker({
    value,
    users,
}: {
    value: string | null;
    users?: EndUser[];
}) {
    // The selected user may be outside the list (or the page has none), so still offer it for the trigger to show.
    const options = [
        ...(users ?? []),
        ...(value && !users?.some((user) => user.id === value)
            ? [{ id: value, email: null, count: null }]
            : []),
    ];

    return (
        <Select
            value={value ?? '__all__'}
            onValueChange={(next) =>
                visitWithFilter('user_id', next === '__all__' ? null : next)
            }
            disabled={!users}
        >
            <SelectTrigger
                className="h-8 w-40 text-xs"
                title={!users ? 'Not used on this page' : undefined}
            >
                <div className="flex min-w-0 items-center gap-1.5">
                    <Users className="h-3.5 w-3.5 shrink-0" />
                    <SelectValue placeholder="All Users" />
                </div>
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="__all__">All Users</SelectItem>
                {options.map((user) => (
                    <SelectItem key={user.id} value={user.id}>
                        {user.email ?? user.id}
                        {user.count !== null ? ` (${user.count})` : ''}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

function EnvironmentPicker() {
    const project = usePage<SharedProps>().props.currentProject;

    if (!project || project.environments.length < 2) {
        return null;
    }

    const selected = project.selected_environments;
    const label =
        selected.length === 0
            ? 'All environments'
            : project.environments
                  .filter((environment) => selected.includes(environment.slug))
                  .map((environment) => environment.name)
                  .join(', ');

    const allSlugs = project.environments.map(
        (environment) => environment.slug,
    );
    const isAll = selected.length === 0;
    const isChecked = (slug: string) => isAll || selected.includes(slug);

    const visit = (next: string[]) => {
        // An empty selection means "all", so selecting every environment (or none) collapses to it.
        const nextSelected = next.length < allSlugs.length ? next : [];

        const url = new URL(window.location.href);
        // Inertia rewrites env[] as env[0], env[1], ..., so drop every variant before re-adding.
        [...url.searchParams.keys()]
            .filter((key) => key === 'env' || key.startsWith('env['))
            .forEach((key) => url.searchParams.delete(key));
        url.searchParams.delete('page');
        nextSelected.forEach((current) =>
            url.searchParams.append('env[]', current),
        );

        // The server remembers the selection, so "all" has to be sent explicitly.
        if (nextSelected.length === 0) {
            url.searchParams.set('env', '');
        }

        router.visit(url.pathname + url.search, {
            preserveScroll: true,
            // Keep the menu mounted so several environments can be toggled in one go.
            preserveState: true,
            // Sync visit (cancels the previous one); the optimistic props make rapid toggles build on each other.
            async: false,
            optimistic: () => ({
                currentProject: {
                    ...project,
                    selected_environments: nextSelected,
                },
            }),
        });
    };

    const toggle = (slug: string, checked: boolean) => {
        const current = isAll ? allSlugs : selected;
        visit(
            checked
                ? [...current, slug]
                : current.filter((existing) => existing !== slug),
        );
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="outline"
                    size="sm"
                    className="h-8 max-w-56 gap-1.5 text-xs"
                >
                    <Layers className="h-3.5 w-3.5 shrink-0" />
                    <span className="truncate">{label}</span>
                    <ChevronDown className="h-3.5 w-3.5 shrink-0" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuCheckboxItem
                    checked={isAll}
                    onSelect={(event) => event.preventDefault()}
                    onCheckedChange={() => visit([])}
                >
                    All environments
                </DropdownMenuCheckboxItem>
                <DropdownMenuSeparator />
                {project.environments.map((environment) => (
                    <DropdownMenuCheckboxItem
                        key={environment.id}
                        checked={isChecked(environment.slug)}
                        onSelect={(event) => event.preventDefault()}
                        onCheckedChange={(checked) =>
                            toggle(environment.slug, checked)
                        }
                    >
                        {environment.name}
                    </DropdownMenuCheckboxItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
