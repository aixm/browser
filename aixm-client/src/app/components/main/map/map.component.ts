import { Component, OnInit, ViewChild, inject, ChangeDetectionStrategy } from '@angular/core';

import { ActivatedRoute } from '@angular/router';
import * as L            from 'leaflet';
import { finalize, forkJoin, Observable } from 'rxjs';
import { MatIconModule } from '@angular/material/icon';
import { MatMenuModule, MatMenuTrigger } from '@angular/material/menu';
import { MatProgressBarModule } from '@angular/material/progress-bar';
import { FeatureHit, FeatureHitEvent, FeatureTypeLayersControl, LayerTreeNode } from './controls/feature-type-layers.control';
import { DatasetsPanelComponent, DatasetToggleEvent } from './datasets-panel/datasets-panel.component';
import { FeaturePropertiesPanelComponent, FeatureSelection } from './feature-properties-panel/feature-properties-panel.component';
import { LayersTreeComponent, LayerToggleEvent } from './layers-tree/layers-tree.component';
import { DatasetGeoJsonService } from './services/dataset-geojson.service';
import { FeatureStyleService }   from './services/feature-style.service';
import { IconTemplateService }   from './services/icon-template.service';

@Component({
    selector: 'app-map',
    imports: [DatasetsPanelComponent, FeaturePropertiesPanelComponent, LayersTreeComponent, MatIconModule, MatMenuModule, MatProgressBarModule],
    templateUrl: './map.component.html',
    changeDetection: ChangeDetectionStrategy.Eager,
    styleUrl: './map.component.scss'
})
export class MapComponent implements OnInit {
  private route = inject(ActivatedRoute);
  private datasetGeoJsonService = inject(DatasetGeoJsonService);
  private featureStyleService = inject(FeatureStyleService);
  private iconTemplateService = inject(IconTemplateService);

  @ViewChild('featurePickerTrigger') private featurePickerTrigger!: MatMenuTrigger;

  map!: L.Map;
  /** the dataset passed via the route's query param, pre-checked in the datasets panel */
  datasetId: number | null = null;
  layersTreeNodes: LayerTreeNode[] = [];
  /** true while any async map operation (styles/icons/geojson loads) is in flight */
  loading = false;
  /** the feature currently shown in the properties panel (selected via a map click) */
  inspectedFeature: FeatureSelection | null = null;
  /** candidate features awaiting disambiguation (>1 feature under one click point) */
  pendingHits: FeatureHit[] = [];
  menuPosition = { x: 0, y: 0 };
  private pendingRequests = 0;
  private activeDatasetIds: Set<number> = new Set();
  private featureTypeLayers!: FeatureTypeLayersControl;

  ngOnInit(): void {
    // MAP
    this.map = L.map('map', {
      center: [50.9, 4.3],
      zoom: 7,
      zoomControl: false,
      preferCanvas: true
    });

    const tiles = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 18,
      minZoom: 3,
      attribution: '&copy; <a href="http://www.openstreetmap.org/copyright">OpenStreetMap</a>'
    });
    tiles.addTo(this.map);

    // add scale control
    L.control.scale({position: 'bottomleft', imperial: true, metric: true}).addTo(this.map);

    this.featureTypeLayers = new FeatureTypeLayersControl(this.map, this.featureStyleService, this.iconTemplateService);

    // click: select the feature on the map (highlight it) and show its properties
    this.featureTypeLayers.featureClicked.subscribe((event: FeatureHitEvent): void => {
      this.handleHits(event);
    });

    this.map.on('moveend', (): void => {
      this.refreshActiveDatasets();
    });

    const datasetId: string | null = this.route.snapshot.queryParamMap.get('dataset');
    if (datasetId) {
      this.datasetId = Number(datasetId);
      this.activeDatasetIds.add(this.datasetId);
      this.track(this.whenStylesReady()).subscribe((): void => {
        this.loadDatasetFully(this.datasetId!);
      });
    } else {
      // styles/icons still need loading before any dataset is toggled on from the panel
      this.track(this.whenStylesReady()).subscribe();
    }
  }

  onDatasetToggled(event: DatasetToggleEvent): void {
    if (event.active) {
      this.activeDatasetIds.add(event.datasetId);
      this.track(this.whenStylesReady()).subscribe((): void => {
        this.loadDatasetFully(event.datasetId);
      });
    } else {
      this.activeDatasetIds.delete(event.datasetId);
      this.featureTypeLayers.removeDataset(event.datasetId);
      this.refreshTree();
    }
  }

  onLayerToggled(event: LayerToggleEvent): void {
    this.featureTypeLayers.toggle(event.featureType, event.subType, event.checked);
    this.refreshTree();
  }

  /** a short, human label for one candidate in the disambiguation menu */
  featureLabel(hit: FeatureHit): string {
    const properties: Record<string, any> = hit.feature.properties || {};
    const name: string = properties['name'] || properties['designator'] || properties['gmlIdentifierValue'] || hit.featureType;
    return `${name} (${hit.featureType})`;
  }

  /** user picked one candidate from the disambiguation menu */
  resolvePendingHit(hit: FeatureHit): void {
    this.resolveHit(hit);
  }

  private handleHits(event: FeatureHitEvent): void {
    if (event.hits.length === 0) {
      // clicked empty map - deselect whatever was selected/shown
      this.featureTypeLayers.clearSelection();
      this.inspectedFeature = null;
      return;
    }
    if (event.hits.length === 1) {
      this.resolveHit(event.hits[0]);
      return;
    }
    this.pendingHits = event.hits;
    const mapRect: DOMRect = this.map.getContainer().getBoundingClientRect();
    this.menuPosition = {
      x: event.originalEvent.clientX - mapRect.left,
      y: event.originalEvent.clientY - mapRect.top,
    };
    this.featurePickerTrigger.openMenu();
  }

  private resolveHit(hit: FeatureHit): void {
    this.featureTypeLayers.selectFeature(hit);
    this.inspectedFeature = {
      featureType: hit.featureType,
      properties: hit.feature.properties || {},
      tooltip: this.featureStyleService.getTooltip(hit.featureType),
    };
  }

  /**
   * Fetches one dataset's geojson unscoped (no bbox - the full dataset) and fits the map to
   * everything now loaded (every active dataset, not just this one), used both for the initial
   * dataset-from-the-route load and whenever a dataset gets checked in the datasets panel.
   * Subsequent pan/zoom refreshes go through refreshActiveDatasets() instead, bbox-scoped.
   */
  private loadDatasetFully(datasetId: number): void {
    this.track(this.datasetGeoJsonService.getGeoJson(datasetId)).subscribe((layersData: Record<string, any>): void => {
      this.featureTypeLayers.apply(datasetId, layersData);
      this.refreshTree();
      const bounds: L.LatLngBounds = this.featureTypeLayers.getBounds();
      if (bounds.isValid()) {
        this.map.fitBounds(bounds);
      }
    });
  }

  private refreshActiveDatasets(): void {
    if (this.activeDatasetIds.size === 0) {
      return;
    }
    const bbox: string = this.toBboxString(this.map.getBounds());
    this.activeDatasetIds.forEach((datasetId: number): void => {
      this.track(this.datasetGeoJsonService.getGeoJson(datasetId, bbox)).subscribe((layersData: Record<string, any>): void => {
        this.featureTypeLayers.apply(datasetId, layersData);
        this.refreshTree();
      });
    });
  }

  /** resolves once feature styles/icons are loaded - safe to call repeatedly, both services replay their cached load(). */
  private whenStylesReady(): Observable<unknown> {
    return forkJoin([this.featureStyleService.load(), this.iconTemplateService.load()]);
  }

  private refreshTree(): void {
    this.layersTreeNodes = this.featureTypeLayers.getTreeNodes();
  }

  private toBboxString(bounds: L.LatLngBounds): string {
    return `${bounds.getWest()},${bounds.getSouth()},${bounds.getEast()},${bounds.getNorth()}`;
  }

  /** wraps an async map operation so the progress bar reflects however many are in flight */
  private track<T>(source: Observable<T>): Observable<T> {
    this.pendingRequests++;
    this.loading = true;
    return source.pipe(finalize((): void => {
      this.pendingRequests--;
      this.loading = this.pendingRequests > 0;
    }));
  }

}
