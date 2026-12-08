import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  HostListener,
  computed,
  effect,
  inject,
  input,
  output,
  signal,
  viewChild,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { MatIconModule } from '@angular/material/icon';
import { MatProgressSpinnerModule } from '@angular/material/progress-spinner';
import { MatTooltipModule } from '@angular/material/tooltip';
import { Subject, debounceTime, distinctUntilChanged, firstValueFrom, switchMap, of, catchError, tap } from 'rxjs';

import {
  NetworkChildren,
  NetworkNode,
  NetworkSearchFilters,
  NetworkTreeApi,
} from '@core/models/connector-network.model';

/** Fixed geometry of the tree canvas (CSS px at zoom 1). */
const NODE_W = 244;
const NODE_H = 112;
const GAP_X = 28;
const GAP_Y = 68;
const SLOT = NODE_W + GAP_X;
const ROW = NODE_H + GAP_Y;
const PAD = 56;
const MIN_ZOOM = 0.08;
/** Lowest zoom the automatic "fit" will pick; below this the tree is unreadable. */
const MIN_FIT_ZOOM = 0.3;
const MAX_ZOOM = 1.6;
/** Expand-all stops after this many visible nodes so very large networks stay responsive. */
const EXPAND_ALL_CAP = 300;
/** Sentinel id of the virtual "all independent networks" root used in the admin console. */
const VIRTUAL_ROOT = 0;

interface TreeState {
  data: NetworkNode;
  childIds: number[];
  loaded: boolean;
  expanded: boolean;
  loading: boolean;
  page: number;
  lastPage: number;
  total: number;
  virtual?: boolean;
}

interface LaidNode {
  kind: 'node' | 'more';
  id: number;
  parentId: number | null;
  x: number;
  y: number;
  depth: number;
  state: TreeState;
}

interface Link {
  key: string;
  d: string;
}

interface Lane {
  depth: number;
  y: number;
}

export interface DesignationOption {
  level: number;
  label: string;
}

/**
 * Interactive organisation tree for the connector network.
 *
 * Scales by being lazy: only the children of an expanded node are ever
 * fetched (one page at a time) and only expanded nodes are rendered, so a
 * network of any size costs the same as what the user has opened. The
 * backend decides what the caller may see; this component never builds
 * parent/child links itself beyond what the API returns.
 */
@Component({
  selector: 'app-network-tree',
  standalone: true,
  imports: [FormsModule, MatIconModule, MatProgressSpinnerModule, MatTooltipModule],
  templateUrl: './network-tree.component.html',
  styleUrl: './network-tree.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class NetworkTreeComponent {
  private readonly destroyRef = inject(DestroyRef);

  readonly api = input.required<NetworkTreeApi>();
  readonly designations = input<DesignationOption[]>([]);
  /** Highest generation the viewer's network reaches (bounds the generation filter). */
  readonly maxGeneration = input(0);
  /** Admin mode: the top of the tree is a virtual node holding every independent root. */
  readonly adminMode = input(false);
  readonly showWorkspaceLink = input(false);
  readonly height = input('620px');

  readonly selectedId = input<number | null>(null);
  readonly nodeSelected = output<NetworkNode>();
  readonly openWorkspace = output<void>();
  readonly inviteRequested = output<void>();

  private readonly host = viewChild.required<ElementRef<HTMLElement>>('host');
  private readonly viewport = viewChild.required<ElementRef<HTMLElement>>('viewport');

  protected readonly nodeW = NODE_W;
  protected readonly nodeH = NODE_H;

  // ---- data state
  protected readonly states = signal<Map<number, TreeState>>(new Map());
  protected readonly rootId = signal<number | null>(null);
  protected readonly loading = signal(true);
  protected readonly error = signal<string | null>(null);
  protected readonly notice = signal<string | null>(null);
  protected readonly busy = signal(false);

  // ---- camera
  protected readonly tx = signal(0);
  protected readonly ty = signal(0);
  protected readonly zoom = signal(1);
  protected readonly isFullscreen = signal(false);
  protected readonly panning = signal(false);
  /** Below this zoom the cards drop secondary detail so wide levels stay legible. */
  protected readonly compact = computed(() => this.zoom() < 0.5);
  protected readonly zoomPercent = computed(() => Math.round(this.zoom() * 100));
  protected readonly transform = computed(
    () => `translate(${this.tx()}px, ${this.ty()}px) scale(${this.zoom()})`,
  );

  // ---- search / filters
  protected readonly term = signal('');
  protected readonly designationFilter = signal<number | ''>('');
  protected readonly statusFilter = signal('');
  protected readonly generationFilter = signal<number | ''>('');
  protected readonly filtersOpen = signal(false);
  protected readonly results = signal<NetworkNode[]>([]);
  protected readonly resultsTotal = signal(0);
  protected readonly resultsOpen = signal(false);
  protected readonly searching = signal(false);
  protected readonly highlightId = signal<number | null>(null);

  protected readonly statusOptions = [
    { value: 'active', label: 'Active' },
    { value: 'pending_verification', label: 'Pending verification' },
    { value: 'inactive', label: 'Inactive' },
    { value: 'suspended', label: 'Suspended' },
  ];

  protected readonly generationOptions = computed(() =>
    Array.from({ length: Math.max(0, this.maxGeneration()) }, (_, i) => i + 1),
  );

  protected readonly filtersActive = computed(
    () =>
      this.designationFilter() !== '' ||
      this.statusFilter() !== '' ||
      this.generationFilter() !== '' ||
      this.term().trim() !== '',
  );

  private readonly query$ = new Subject<NetworkSearchFilters>();

  // ---- layout (pure function of the loaded + expanded state)
  protected readonly layout = computed(() => this.computeLayout());
  protected readonly canvasSize = computed(() => {
    const l = this.layout();
    return { w: l.width, h: l.height };
  });
  protected readonly visibleCount = computed(
    () => this.layout().nodes.filter((n) => n.kind === 'node' && !n.state.virtual).length,
  );

  // pointer bookkeeping (not reactive)
  private readonly pointers = new Map<number, { x: number; y: number }>();
  private lastPan: { x: number; y: number } | null = null;
  private pinchStart: { dist: number; zoom: number } | null = null;
  private moved = false;
  private dragOrigin: { x: number; y: number } | null = null;
  private fitPending = false;

  constructor() {
    // (Re)load whenever the transport changes.
    effect(() => {
      this.api();
      this.adminMode();
      queueMicrotask(() => void this.init());
    });

    // Debounced server-side search across the whole (permitted) network.
    this.query$
      .pipe(
        debounceTime(280),
        distinctUntilChanged((a, b) => JSON.stringify(a) === JSON.stringify(b)),
        tap(() => this.searching.set(true)),
        switchMap((filters) =>
          this.api()
            .search({ ...filters, per_page: 12 })
            .pipe(catchError(() => of(null))),
        ),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe((page) => {
        this.searching.set(false);
        this.results.set(page?.items ?? []);
        this.resultsTotal.set(page?.meta.total ?? 0);
        this.resultsOpen.set(this.filtersActive());
      });

    // Fit the camera once a freshly loaded layout has been painted.
    effect(() => {
      this.layout();
      if (this.fitPending) {
        this.fitPending = false;
        queueMicrotask(() => this.fit());
      }
    });
  }

  // =============================================================== loading

  protected async init(): Promise<void> {
    this.loading.set(true);
    this.error.set(null);
    this.notice.set(null);
    this.states.set(new Map());
    this.rootId.set(null);
    this.results.set([]);
    this.resultsOpen.set(false);

    try {
      const api = this.api();
      if (this.adminMode() || !api.rootNode) {
        const virtual: NetworkNode = {
          id: VIRTUAL_ROOT,
          connector_code: '',
          name: 'All independent networks',
          status: 'active',
          is_active: true,
          designation_level: 0,
          designation: '',
          network_depth: 0,
          direct_count: 0,
          network_size: 0,
          parent_id: null,
          generation: 0,
          joined_at: null,
          has_children: true,
        };
        this.put(VIRTUAL_ROOT, { ...this.blank(virtual), virtual: true, expanded: true });
        this.rootId.set(VIRTUAL_ROOT);
        await this.loadChildren(VIRTUAL_ROOT, 1);
      } else {
        const root = await firstValueFrom(api.rootNode());
        this.put(root.id, { ...this.blank(root), expanded: true });
        this.rootId.set(root.id);
        await this.loadChildren(root.id, 1);
      }
      this.fitPending = true;
    } catch {
      this.error.set('We could not load your network. Please try again.');
    } finally {
      this.loading.set(false);
    }
  }

  private blank(data: NetworkNode): TreeState {
    return {
      data,
      childIds: [],
      loaded: false,
      expanded: false,
      loading: false,
      page: 0,
      lastPage: 1,
      total: 0,
    };
  }

  private put(id: number, state: TreeState): void {
    this.states.update((m) => new Map(m).set(id, state));
  }

  private patch(id: number, changes: Partial<TreeState>): void {
    this.states.update((m) => {
      const current = m.get(id);
      return current ? new Map(m).set(id, { ...current, ...changes }) : m;
    });
  }

  /** Loads one page of children (page 1 on first expand) and appends them. */
  private async loadChildren(parentId: number, page: number): Promise<NetworkChildren | null> {
    this.patch(parentId, { loading: true });
    try {
      const result = await firstValueFrom(
        this.api().children(parentId === VIRTUAL_ROOT ? null : parentId, page),
      );

      this.states.update((m) => {
        const next = new Map(m);
        const parent = next.get(parentId);
        if (!parent) {
          return m;
        }
        const ids = page === 1 ? [] : [...parent.childIds];
        for (const child of result.items) {
          if (!next.has(child.id) || next.get(child.id)?.data !== child) {
            const existing = next.get(child.id);
            next.set(child.id, existing ? { ...existing, data: child } : this.blank(child));
          }
          if (!ids.includes(child.id)) {
            ids.push(child.id);
          }
        }
        next.set(parentId, {
          ...parent,
          childIds: ids,
          loaded: true,
          loading: false,
          page: result.meta.current_page,
          lastPage: result.meta.last_page,
          total: result.meta.total,
        });
        return next;
      });

      return result;
    } catch {
      this.patch(parentId, { loading: false });
      this.notice.set('Some connectors could not be loaded. Try again.');
      return null;
    }
  }

  // ============================================================ expand/collapse

  protected async toggle(id: number): Promise<void> {
    const st = this.states().get(id);
    if (!st || st.virtual) {
      return;
    }
    if (st.expanded) {
      this.patch(id, { expanded: false });
      return;
    }
    this.patch(id, { expanded: true });
    if (!st.loaded) {
      await this.loadChildren(id, 1);
    }
  }

  protected async loadMore(parentId: number): Promise<void> {
    const st = this.states().get(parentId);
    if (st && !st.loading && st.page < st.lastPage) {
      await this.loadChildren(parentId, st.page + 1);
    }
  }

  protected async expandAll(): Promise<void> {
    if (this.busy()) {
      return;
    }
    this.busy.set(true);
    this.notice.set(null);
    try {
      let frontier = this.collapsedWithChildren();
      while (frontier.length > 0) {
        if (this.visibleCount() >= EXPAND_ALL_CAP) {
          this.notice.set(
            `Showing the first ${EXPAND_ALL_CAP} connectors. Expand branches individually or use search for the rest.`,
          );
          break;
        }
        for (const id of frontier) {
          if (this.visibleCount() >= EXPAND_ALL_CAP) {
            break;
          }
          this.patch(id, { expanded: true });
          if (!this.states().get(id)?.loaded) {
            await this.loadChildren(id, 1);
          }
        }
        frontier = this.collapsedWithChildren();
      }
      queueMicrotask(() => this.fit());
    } finally {
      this.busy.set(false);
    }
  }

  private collapsedWithChildren(): number[] {
    const out: number[] = [];
    const visit = (id: number): void => {
      const st = this.states().get(id);
      if (!st) {
        return;
      }
      if (!st.expanded && st.data.has_children && !st.virtual) {
        out.push(id);
        return;
      }
      if (st.expanded) {
        st.childIds.forEach(visit);
      }
    };
    const root = this.rootId();
    if (root !== null) {
      visit(root);
    }
    return out;
  }

  protected collapseAll(): void {
    const root = this.rootId();
    this.states.update((m) => {
      const next = new Map(m);
      next.forEach((st, id) => next.set(id, { ...st, expanded: id === root }));
      return next;
    });
    this.notice.set(null);
    queueMicrotask(() => this.fit());
  }

  // ================================================================== layout

  private computeLayout(): {
    nodes: LaidNode[];
    links: Link[];
    lanes: Lane[];
    width: number;
    height: number;
  } {
    const root = this.rootId();
    const m = this.states();
    const nodes: LaidNode[] = [];
    const links: Link[] = [];
    let cursor = 0;
    let maxDepth = 0;

    if (root === null || !m.has(root)) {
      return { nodes, links, lanes: [], width: 0, height: 0 };
    }

    // Returns the centre x (in slots) of the placed subtree.
    const place = (id: number, depth: number, parentId: number | null): number => {
      const st = m.get(id)!;
      maxDepth = Math.max(maxDepth, depth);
      const showKids = st.expanded && st.childIds.length > 0;
      const hasMore = st.expanded && st.page < st.lastPage;
      const centres: number[] = [];

      if (showKids) {
        for (const childId of st.childIds) {
          if (m.has(childId)) {
            centres.push(place(childId, depth + 1, id));
          }
        }
      }
      if (hasMore) {
        const slot = cursor++;
        maxDepth = Math.max(maxDepth, depth + 1);
        nodes.push({ kind: 'more', id: -id - 1, parentId: id, x: slot, y: depth + 1, depth: depth + 1, state: st });
        centres.push(slot);
      }

      let centre: number;
      if (centres.length === 0) {
        centre = cursor++;
      } else {
        centre = (centres[0] + centres[centres.length - 1]) / 2;
      }
      nodes.push({ kind: 'node', id, parentId, x: centre, y: depth, depth, state: st });
      return centre;
    };

    place(root, 0, null);

    // Convert slots → pixels and derive links from final positions.
    const byId = new Map<number, LaidNode>();
    for (const n of nodes) {
      n.x = PAD + n.x * SLOT + NODE_W / 2;
      n.y = PAD + n.y * ROW;
      byId.set(n.id, n);
    }
    for (const n of nodes) {
      if (n.parentId === null) {
        continue;
      }
      const parent = byId.get(n.parentId);
      if (!parent) {
        continue;
      }
      const px = parent.x;
      const py = parent.y + NODE_H;
      const mid = py + GAP_Y / 2;
      links.push({ key: `${n.parentId}-${n.id}`, d: `M${px} ${py} V${mid} H${n.x} V${n.y}` });
    }

    const lanes: Lane[] = Array.from({ length: maxDepth + 1 }, (_, depth) => ({
      depth,
      y: PAD + depth * ROW,
    }));

    return {
      nodes,
      links,
      lanes,
      width: PAD * 2 + Math.max(1, cursor) * SLOT - GAP_X,
      height: PAD * 2 + (maxDepth + 1) * ROW - GAP_Y,
    };
  }

  // =================================================================== camera

  private viewportSize(): { w: number; h: number } {
    const el = this.viewport().nativeElement;
    return { w: el.clientWidth, h: el.clientHeight };
  }

  protected fit(): void {
    const { w, h } = this.canvasSize();
    const vp = this.viewportSize();
    if (w === 0 || vp.w === 0) {
      return;
    }
    const k = Math.min(1, vp.w / w, vp.h / h);
    // A very wide/tall tree would "fit" only at an unreadable zoom; floor it
    // and anchor on the root instead (users can still zoom out manually).
    const clamped = Math.max(MIN_FIT_ZOOM, Math.min(MAX_ZOOM, k));
    this.zoom.set(clamped);
    if (k < MIN_FIT_ZOOM) {
      const root = this.layout().nodes.find((n) => n.id === this.rootId());
      this.tx.set(root ? vp.w / 2 - root.x * clamped : (vp.w - w * clamped) / 2);
      this.ty.set(12);
      return;
    }
    this.tx.set((vp.w - w * clamped) / 2);
    // Keep the top of the tree in view when it is taller than the viewport.
    this.ty.set(h * clamped < vp.h ? (vp.h - h * clamped) / 2 : 12);
  }

  protected reset(): void {
    this.zoom.set(1);
    const root = this.layout().nodes.find((n) => n.id === this.rootId());
    const vp = this.viewportSize();
    this.tx.set(root ? vp.w / 2 - root.x : 0);
    this.ty.set(32);
  }

  protected zoomBy(factor: number, cx?: number, cy?: number): void {
    const vp = this.viewportSize();
    const px = cx ?? vp.w / 2;
    const py = cy ?? vp.h / 2;
    const old = this.zoom();
    const next = Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, old * factor));
    const ratio = next / old;
    this.tx.set(px - (px - this.tx()) * ratio);
    this.ty.set(py - (py - this.ty()) * ratio);
    this.zoom.set(next);
  }

  protected centreOn(id: number): void {
    const n = this.layout().nodes.find((x) => x.kind === 'node' && x.id === id);
    if (!n) {
      return;
    }
    const vp = this.viewportSize();
    const k = Math.max(0.8, Math.min(1, this.zoom()));
    this.zoom.set(k);
    this.tx.set(vp.w / 2 - n.x * k);
    this.ty.set(vp.h / 2 - (n.y + NODE_H / 2) * k);
  }

  protected onWheel(event: WheelEvent): void {
    event.preventDefault();
    const rect = this.viewport().nativeElement.getBoundingClientRect();
    this.zoomBy(Math.exp(-event.deltaY * 0.0016), event.clientX - rect.left, event.clientY - rect.top);
  }

  protected onPointerDown(event: PointerEvent): void {
    if ((event.target as HTMLElement).closest('[data-no-pan]')) {
      return;
    }
    // No pointer capture yet: capturing here would retarget the eventual
    // click to the viewport and swallow clicks on node buttons. It is taken
    // in onPointerMove once the gesture is actually a drag.
    this.pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
    this.dragOrigin = { x: event.clientX, y: event.clientY };
    this.moved = false;

    if (this.pointers.size === 1) {
      this.lastPan = { x: event.clientX, y: event.clientY };
      this.panning.set(true);
    } else if (this.pointers.size === 2) {
      const [a, b] = [...this.pointers.values()];
      this.pinchStart = { dist: Math.hypot(a.x - b.x, a.y - b.y), zoom: this.zoom() };
    }
  }

  protected onPointerMove(event: PointerEvent): void {
    if (!this.pointers.has(event.pointerId)) {
      return;
    }
    this.pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });

    if (this.pointers.size === 2 && this.pinchStart) {
      const [a, b] = [...this.pointers.values()];
      const dist = Math.hypot(a.x - b.x, a.y - b.y);
      const rect = this.viewport().nativeElement.getBoundingClientRect();
      const target = this.pinchStart.zoom * (dist / this.pinchStart.dist);
      this.zoomBy(target / this.zoom(), (a.x + b.x) / 2 - rect.left, (a.y + b.y) / 2 - rect.top);
      this.moved = true;
      return;
    }

    if (this.lastPan) {
      const dx = event.clientX - this.lastPan.x;
      const dy = event.clientY - this.lastPan.y;
      if (!this.moved && this.dragOrigin) {
        const travelled = Math.abs(event.clientX - this.dragOrigin.x) + Math.abs(event.clientY - this.dragOrigin.y);
        if (travelled < 5) {
          return; // still a click
        }
        this.moved = true;
        this.viewport().nativeElement.setPointerCapture(event.pointerId);
      }
      this.tx.update((v) => v + dx);
      this.ty.update((v) => v + dy);
      this.lastPan = { x: event.clientX, y: event.clientY };
    }
  }

  protected onPointerUp(event: PointerEvent): void {
    this.pointers.delete(event.pointerId);
    this.pinchStart = null;
    this.dragOrigin = null;
    if (this.pointers.size === 0) {
      this.lastPan = null;
      this.panning.set(false);
    } else if (this.pointers.size === 1) {
      const [p] = [...this.pointers.values()];
      this.lastPan = { x: p.x, y: p.y };
    }
  }

  /** Swallow the click that ends a drag so panning never selects a node. */
  protected wasDrag(): boolean {
    const was = this.moved;
    this.moved = false;
    return was;
  }

  // ============================================================== fullscreen

  protected async toggleFullscreen(): Promise<void> {
    const el = this.host().nativeElement;
    if (document.fullscreenElement) {
      await document.exitFullscreen();
    } else if (el.requestFullscreen) {
      await el.requestFullscreen();
    }
  }

  @HostListener('document:fullscreenchange')
  protected onFullscreenChange(): void {
    this.isFullscreen.set(document.fullscreenElement === this.host().nativeElement);
    setTimeout(() => this.fit(), 60);
  }

  // =============================================================== selection

  protected select(node: LaidNode): void {
    if (this.wasDrag() || node.kind !== 'node' || node.state.virtual) {
      return;
    }
    this.nodeSelected.emit(node.state.data);
  }

  protected openMore(node: LaidNode): void {
    if (!this.wasDrag()) {
      void this.loadMore(node.parentId!);
    }
  }

  // ======================================================== search + filters

  protected onTerm(value: string): void {
    this.term.set(value);
    this.runQuery();
  }

  protected onFilter(kind: 'designation' | 'status' | 'generation', value: string): void {
    if (kind === 'designation') {
      this.designationFilter.set(value === '' ? '' : Number(value));
    } else if (kind === 'status') {
      this.statusFilter.set(value);
    } else {
      this.generationFilter.set(value === '' ? '' : Number(value));
    }
    this.runQuery();
  }

  protected clearFilters(): void {
    this.term.set('');
    this.designationFilter.set('');
    this.statusFilter.set('');
    this.generationFilter.set('');
    this.results.set([]);
    this.resultsOpen.set(false);
    this.highlightId.set(null);
  }

  private runQuery(): void {
    if (!this.filtersActive()) {
      this.results.set([]);
      this.resultsOpen.set(false);
      return;
    }
    this.query$.next({
      search: this.term().trim(),
      designation: this.designationFilter(),
      status: this.statusFilter(),
      generation: this.adminMode() ? '' : this.generationFilter(),
    });
  }

  /** Matches loaded nodes against the active filters so the rest dim. */
  protected dimmed(node: LaidNode): boolean {
    if (!this.filtersActive() || node.kind !== 'node' || node.state.virtual) {
      return false;
    }
    const d = node.state.data;
    const t = this.term().trim().toLowerCase();
    const matches =
      (this.designationFilter() === '' || d.designation_level === this.designationFilter()) &&
      (this.statusFilter() === '' || d.status === this.statusFilter()) &&
      (this.generationFilter() === '' || node.depth === this.generationFilter()) &&
      (t === '' || d.name.toLowerCase().includes(t) || d.connector_code.toLowerCase().includes(t));
    return !matches;
  }

  /** Expand the branch down to a search result, then select and centre it. */
  protected async reveal(target: NetworkNode): Promise<void> {
    this.resultsOpen.set(false);
    this.busy.set(true);
    this.notice.set(null);
    try {
      const path = await firstValueFrom(this.api().path(target.id));
      let parent = this.rootId() ?? VIRTUAL_ROOT;

      // Admin paths start at an independent root, which hangs off the virtual
      // root; a connector's path starts at themselves (already the tree root).
      const steps = parent === VIRTUAL_ROOT ? path : path.slice(path.indexOf(parent) + 1);

      for (const id of steps) {
        await this.ensureChild(parent, id);
        if (this.states().has(id)) {
          if (id !== target.id) {
            this.patch(id, { expanded: true });
          }
          parent = id;
        } else {
          break;
        }
      }
      this.patch(this.rootId()!, { expanded: true });

      this.highlightId.set(target.id);
      const st = this.states().get(target.id);
      if (st) {
        this.nodeSelected.emit(st.data);
        setTimeout(() => this.centreOn(target.id), 40);
      } else {
        this.notice.set('That connector could not be located in the tree.');
      }
    } catch {
      this.notice.set('That connector could not be located in the tree.');
    } finally {
      this.busy.set(false);
    }
  }

  /** Pages through a parent's children until `childId` is loaded. */
  private async ensureChild(parentId: number, childId: number): Promise<void> {
    this.patch(parentId, { expanded: true });
    let st = this.states().get(parentId);
    if (st && !st.loaded) {
      await this.loadChildren(parentId, 1);
      st = this.states().get(parentId);
    }
    let guard = 0;
    while (st && !st.childIds.includes(childId) && st.page < st.lastPage && guard++ < 200) {
      await this.loadChildren(parentId, st.page + 1);
      st = this.states().get(parentId);
    }
  }

  // ================================================================ helpers

  protected initials(name: string): string {
    const parts = name.trim().split(/\s+/).filter(Boolean);
    return ((parts[0]?.[0] ?? '') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase() || '?';
  }

  protected isRoot(node: LaidNode): boolean {
    return node.id === this.rootId() && !node.state.virtual;
  }

  protected laneLabel(depth: number): string {
    if (this.adminMode()) {
      return depth === 0 ? 'Platform' : `Level ${depth}`;
    }
    return depth === 0 ? 'You' : `Gen ${depth}`;
  }

  protected trackNode(_: number, n: LaidNode): string {
    return `${n.kind}:${n.id}`;
  }
}
