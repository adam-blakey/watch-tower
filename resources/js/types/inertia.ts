import type { User } from './auth';

export type ProjectSummary = {
    id: string;
    slug: string;
    name: string;
};

export type EnvironmentSummary = {
    id: string;
    slug: string;
    name: string;
};

export type CurrentProject = ProjectSummary & {
    environment: string;
    open_issues_count: number;
    environments: EnvironmentSummary[];
    selected_environments: string[];
    filters: {
        range: string | null;
        exclude_health_checks: boolean;
        user_id: string | null;
    };
};

export type MaintenanceProblem =
    | {
          key: 'prune_overdue';
          last_run_at: string | null;
          threshold_hours: number;
      }
    | {
          key: 'queue_stalled';
          waiting_since: string;
          threshold_minutes: number;
      };

export type LastPrune = {
    finished_at: string;
    rows_deleted: number | null;
};

export type SharedProps = {
    name: string;
    icon: string | null;
    auth: { user: User | null };
    currentProject: CurrentProject | null;
    projects: ProjectSummary[];
    maintenanceProblems: MaintenanceProblem[];
};

export type NewApiKey = {
    project: string;
    key: string;
};
