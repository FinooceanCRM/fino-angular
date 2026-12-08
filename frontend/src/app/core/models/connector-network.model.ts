import { PaginationMeta } from './lead.model';

/** Leadership designation catalogue is owned by the backend; these are just wire types. */
export interface NetworkNode {
  id: number;
  connector_code: string;
  name: string;
  status: string;
  is_active: boolean;
  designation_level: number;
  designation: string;
  network_depth: number;
  direct_count: number;
  network_size: number;
  parent_id: number | null;
  /** Generations below the viewer (0 = the viewer). Distinct from designation. */
  generation: number | null;
  joined_at: string | null;
  has_children: boolean;
}

export interface NetworkChildren {
  parent: NetworkNode | null;
  items: NetworkNode[];
  meta: PaginationMeta;
}

export interface NetworkPage<T> {
  items: T[];
  meta: PaginationMeta;
}

export interface DesignationProgress {
  level: number;
  label: string;
  max_level: number;
  network_depth: number;
  next: { level: number; label: string; required_depth: number } | null;
  progress_percent: number;
  remaining_generations: number;
  is_max: boolean;
  message: string;
  promoted_at: string | null;
}

export interface NetworkReferral {
  code: string;
  link: string;
  total_registered?: number;
  verified?: number;
  pending_verification?: number;
  recent?: { id: number; name: string; status: string; joined_at: string }[];
}

export interface NetworkOverview {
  connector: { id: number; connector_code: string; name: string; status: string; joined_at: string | null };
  designation: DesignationProgress;
  stats: {
    total_network: number;
    direct_connectors: number;
    indirect_connectors: number;
    active_connectors: number;
    network_depth: number;
    new_this_month: number;
    growth_percent: number | null;
  };
  referral: NetworkReferral;
}

export interface LeadMetrics {
  total_leads: number;
  pending_leads: number;
  approved_leads: number;
  rejected_leads: number;
  converted_leads: number;
  disbursed_amount: number;
  conversion_rate: number;
}

export interface NetworkMember extends NetworkNode {
  email: string;
  phone: string | null;
  city: string | null;
  state: string | null;
  company_name: string | null;
  referred_by_name: string | null;
  next_designation: string | null;
  promoted_at: string | null;
  performance: { personal: LeadMetrics; network: LeadMetrics };
}

export interface JourneyLevel {
  level: number;
  label: string;
  required_depth: number;
  state: 'completed' | 'current' | 'upcoming';
  achieved_at: string | null;
  remaining_generations: number;
}

export interface NetworkJourney {
  current_level: number;
  levels: JourneyLevel[];
  designation: DesignationProgress;
}

export interface NetworkGrowthPoint {
  month: string;
  label: string;
  new: number;
  total: number;
}

export interface NetworkActivityEvent {
  type: 'joined' | 'promotion';
  title: string;
  description: string;
  connector_id: number;
  at: string;
}

export interface NetworkPerformance {
  personal: LeadMetrics;
  network: LeadMetrics;
  monthly: { month: string; label: string; leads: number; converted: number; disbursed: number }[];
  top_connectors: { id: number; connector_code: string; name: string; leads: number; converted: number; disbursed_amount: number }[];
}

export interface NetworkPromotion {
  id: number;
  connector_id: number;
  connector_code: string;
  connector_name: string | null;
  previous_level: number;
  new_level: number;
  new_designation: string;
  triggered_by_name: string | null;
  promoted_at: string;
}

export interface NetworkSearchFilters {
  search?: string;
  designation?: number | '';
  status?: string;
  generation?: number | '';
  page?: number;
  per_page?: number;
}

export interface AdminNetworkOverview {
  stats: {
    total_connectors: number;
    independent_networks: number;
    networked_connectors: number;
    active_connectors: number;
    deepest_network: number;
    new_this_month: number;
  };
  distribution: { level: number; label: string; count: number }[];
  growth: NetworkGrowthPoint[];
  performance: LeadMetrics;
}

/** Transport the tree component talks to — connector and admin workspaces each provide one. */
export interface NetworkTreeApi {
  /** Root node(s) shown at the top: the viewer for connectors, independent roots for admins. */
  rootNode?: () => import('rxjs').Observable<NetworkNode>;
  children: (parentId: number | null, page: number, filters?: NetworkSearchFilters) => import('rxjs').Observable<NetworkChildren>;
  search: (filters: NetworkSearchFilters) => import('rxjs').Observable<NetworkPage<NetworkNode>>;
  path: (id: number) => import('rxjs').Observable<number[]>;
}
