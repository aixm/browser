import { Component, inject, OnDestroy, OnInit, ViewChild, ChangeDetectionStrategy } from '@angular/core';
import { PageEvent }                                                           from '@angular/material/paginator';
import { Sort }                                                                from '@angular/material/sort';
import { MtxGrid, MtxGridColumn }  from '@ng-matero/extensions/grid';
import { Subscription }     from 'rxjs';
import { ApiResponse } from '../../../models/api-response';
import { AuthService }                                                                       from '../../../services/auth.service';
import { SettingsService }                                                                   from '../../../services/settings.service';

interface StoredColumnState {
  field: string;
  hide?: boolean;
}

interface StoredGridState {
  pageSize?: number;
  sortActive?: string;
  sortDirection?: 'asc' | 'desc' | '';
  columns?: StoredColumnState[];
}

@Component({
    selector: 'app-base-grid',
    template: '',
    changeDetection: ChangeDetectionStrategy.Eager,
    styleUrls: [],
})
export class BaseGridComponent implements OnInit, OnDestroy {
  @ViewChild('grid') grid!: MtxGrid;
  public authService!: AuthService;
  private settingsService!: SettingsService;
  loading: boolean = false;
  /** unique per grid - doubles as the localStorage key for persisted column/page/sort state */
  gridName: string = 'GRID';
  columns: MtxGridColumn[] = [];
  defaultColumns: MtxGridColumn[] = [];
  pageEvent: PageEvent = new PageEvent();
  pageSizeOptions: number[] = [10, 25, 50, 100];
  sort: Sort = { active: '', direction: '' };
  searchText: string='';
  rowSelected: any[] = [];
  subscriptions: Subscription[] = [];
  columnMenuHeaderText: string = 'Grid columns tuning';

  constructor() {
    this.authService = inject(AuthService);
    this.settingsService = inject(SettingsService);
  }

  ngOnInit(): void {
    this.columns = this.restoreColumns();
    this.restoreGridState();
    this.subscriptions.push(this.authService.currentUser?.subscribe((): void => {this.refresh()}));
  }

  ngOnDestroy(): void {
    this.subscriptions.forEach((subscription: Subscription): void =>{
      subscription.unsubscribe();
    });
  }

  refresh(): void {
  }

  closeMenu(): void {
    this.grid.columnMenu.menuTrigger.closeMenu();
  }

  storePageState(data: ApiResponse): void {
    this.pageEvent.pageSize = data.meta.pagination.perPage;
    this.pageEvent.length = data.meta.pagination.total;
  }

  handlePageEvent(event: PageEvent): void {
    this.pageEvent = event;
    this.saveGridState();
    this.refresh();
  }

  /** sortChange from the grid - disabled front-end sort, this always re-fetches from the backend */
  handleSortChange(sort: Sort): void {
    this.sort = sort;
    this.pageEvent.pageIndex = 0;
    this.saveGridState();
    this.refresh();
  }

  /** columnChange from the grid's column menu - fires on both visibility toggles and drag-reorder */
  onColumnChange(columns: MtxGridColumn[]): void {
    this.columns = columns;
    this.saveGridState();
  }

  getPageSearchUrl(): string {
    let url: string = `per_page=${this.pageEvent.pageSize ? this.pageEvent.pageSize : 10}&page=${
        this.pageEvent.pageIndex ? this.pageEvent.pageIndex + 1: 1}`;
    if (this.searchText) {
      url += '&search=' + this.searchText;
    }
    if (this.sort.active && this.sort.direction) {
      url += `&sort=${this.sort.active}&direction=${this.sort.direction}`;
    }
    return url;
  }

  private storageKey(): string {
    return `grid.${this.gridName}`;
  }

  /** merges persisted column visibility/order onto defaultColumns - new columns added later by
   * developers still show up (appended), columns removed from defaultColumns are dropped */
  private restoreColumns(): MtxGridColumn[] {
    const state: StoredGridState | null = this.loadGridState();
    if (!state?.columns?.length) {
      return this.defaultColumns;
    }
    const byField: Map<string, MtxGridColumn> = new Map(this.defaultColumns.map((c: MtxGridColumn): [string, MtxGridColumn] => [c.field, c]));
    const ordered: MtxGridColumn[] = [];
    state.columns.forEach((stored: StoredColumnState): void => {
      const original: MtxGridColumn | undefined = byField.get(stored.field);
      if (original) {
        ordered.push({ ...original, hide: stored.hide });
        byField.delete(stored.field);
      }
    });
    byField.forEach((column: MtxGridColumn): number => ordered.push(column));
    return ordered;
  }

  private restoreGridState(): void {
    const state: StoredGridState | null = this.loadGridState();
    if (!state) {
      return;
    }
    if (state.pageSize) {
      this.pageEvent.pageSize = state.pageSize;
    }
    if (state.sortActive) {
      this.sort = { active: state.sortActive, direction: state.sortDirection || '' };
    }
  }

  private saveGridState(): void {
    const state: StoredGridState = {
      pageSize: this.pageEvent.pageSize,
      sortActive: this.sort.active,
      sortDirection: this.sort.direction,
      columns: this.columns.map((c: MtxGridColumn): StoredColumnState => ({ field: c.field, hide: c.hide })),
    };
    this.settingsService.setValue(this.storageKey(), JSON.stringify(state));
  }

  private loadGridState(): StoredGridState | null {
    const raw: string = this.settingsService.getValue(this.storageKey(), '');
    if (!raw) {
      return null;
    }
    try {
      return JSON.parse(raw) as StoredGridState;
    } catch {
      return null;
    }
  }

}
