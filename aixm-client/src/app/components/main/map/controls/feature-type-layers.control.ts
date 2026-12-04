import * as L from 'leaflet';
import { Observable, Subject } from 'rxjs';
import { FeatureStyleService } from '../services/feature-style.service';
import { IconTemplateService } from '../services/icon-template.service';

/** sub-type bucket for features with no "type" property of their own */
const UNSPECIFIED_SUB_TYPE = '(unspecified)';

/** how close (px) a click needs to be to a point marker to count as a hit */
const MARKER_HIT_TOLERANCE_PX = 12;

/**
 * Selection highlight, ported from the LuciadRIA sibling project (aro-pib-map): rather than
 * imposing a fixed accent color, it boosts the feature's own already-resolved opacity (same
 * hue, just more opaque) - fillOpacity for filled shapes/icons, stroke opacity for
 * stroke-only ones. Leaves color/weight untouched either way.
 */
const SELECTION_OPACITY_BOOST = 0.7;

export interface FeatureHit {
  featureType: string;
  feature: GeoJSON.Feature;
  layer: L.Layer;
}

export interface FeatureHitEvent {
  hits: FeatureHit[];
  originalEvent: MouseEvent;
  latlng: L.LatLng;
}

export interface LayerTreeNode {
  key: string;
  label: string;
  count: number;
  checked: boolean;
  /** only meaningful on a feature-type (parent) node */
  indeterminate?: boolean;
  /** present (possibly empty) on feature-type nodes, absent on sub-type leaves */
  children?: LayerTreeNode[];
  /** set on sub-type leaves only, identifying the owning feature type */
  parentKey?: string;
}

/**
 * Manages one Leaflet overlay per (feature type, sub-type) pair - sub-type being each
 * feature's own "type" property value, e.g. Airspace -> CTR/FIR/... - aggregating features
 * from every currently-active dataset. Visibility is driven externally by toggle(), not
 * Leaflet's native layers control; getTreeNodes() reports the current structure/counts/
 * checked state for a tree+search UI to render. Internally, each (feature type, sub-type)
 * pair is a L.FeatureGroup holding one L.GeoJSON sub-layer per dataset, so a single
 * dataset's contribution can be added/replaced/removed without touching the others'.
 * Features are styled (and, for points, iconned) via FeatureStyleService/IconTemplateService,
 * keyed by the feature type.
 *
 * Click handling does its own hit-testing against every visible feature, rather than relying
 * on Leaflet's own per-layer click events: Leaflet's canvas renderer only ever dispatches a
 * click to the single topmost shape under the point (confirmed in its source, Canvas.js
 * _onClick - it iterates every candidate but keeps overwriting one `clickedLayer` variable,
 * firing on just that one), so overlapping features can never be detected that way. Instead,
 * a single map-level click listener re-tests every rendered feature's own `_containsPoint`
 * (the same private method Leaflet's renderer itself calls) or, for point markers, pixel
 * proximity to the click.
 */
export class FeatureTypeLayersControl {
  /** featureType -> subType -> group */
  private readonly groups: Map<string, Map<string, L.FeatureGroup>> = new Map();
  /** featureType -> subType -> datasetId -> layer */
  private readonly datasetSubLayers: Map<string, Map<string, Map<number, L.GeoJSON>>> = new Map();
  /** "<featureType>\u0000<subType>" keys currently toggled off */
  private readonly hidden: Set<string> = new Set();
  /** feature types toggled off wholesale - applied to sub-types discovered later too */
  private readonly hiddenFeatureTypes: Set<string> = new Set();

  private readonly featureClickSubject = new Subject<FeatureHitEvent>();
  readonly featureClicked: Observable<FeatureHitEvent> = this.featureClickSubject.asObservable();

  private selectedLayer: L.Layer | null = null;
  private selectedLayerOriginalStyle: L.PathOptions | null = null;
  private selectedMarkerOriginalIcon: L.Icon | L.DivIcon | undefined;

  constructor(
      private readonly map: L.Map,
      private readonly featureStyleService: FeatureStyleService,
      private readonly iconTemplateService: IconTemplateService
  ) {
    this.map.on('click', (e: L.LeafletMouseEvent): void => {
      this.emitHits(e);
    });
  }

  apply(datasetId: number, layersData: Record<string, any>): void {
    Object.entries(layersData || {}).forEach(([featureType, featureCollection]: [string, any]): void => {
      const bySubType: Map<string, any[]> = this.groupFeaturesBySubType(featureCollection);
      bySubType.forEach((features: any[], subType: string): void => {
        this.setDatasetSubLayer(datasetId, featureType, subType, features);
      });
    });
  }

  /** Removes every layer this dataset contributed, across all feature types/sub-types. */
  removeDataset(datasetId: number): void {
    Array.from(this.groups.entries()).forEach(([featureType, subTypeGroups]: [string, Map<string, L.FeatureGroup>]): void => {
      Array.from(subTypeGroups.keys()).forEach((subType: string): void => {
        const subLayers: Map<number, L.GeoJSON> | undefined = this.datasetSubLayers.get(featureType)?.get(subType);
        const subLayer: L.GeoJSON | undefined = subLayers?.get(datasetId);
        if (!subLayer) {
          return;
        }
        subTypeGroups.get(subType)!.removeLayer(subLayer);
        subLayers!.delete(datasetId);
        if (subLayers!.size === 0) {
          this.disposeSubType(featureType, subType);
        }
      });
    });
  }

  /** Toggle a whole feature type (cascades to every sub-type) or a single sub-type. */
  toggle(featureType: string, subType: string | null, checked: boolean): void {
    if (subType === null) {
      if (checked) {
        this.hiddenFeatureTypes.delete(featureType);
      } else {
        this.hiddenFeatureTypes.add(featureType);
      }
      const subTypeGroups: Map<string, L.FeatureGroup> | undefined = this.groups.get(featureType);
      Array.from(subTypeGroups?.keys() || []).forEach((st: string): void => {
        this.setVisibility(featureType, st, checked);
      });
    } else {
      this.setVisibility(featureType, subType, checked);
    }
  }

  getBounds(): L.LatLngBounds {
    const bounds: L.LatLngBounds = L.latLngBounds([]);
    this.groups.forEach((subTypeGroups: Map<string, L.FeatureGroup>): void => {
      subTypeGroups.forEach((group: L.FeatureGroup): void => {
        bounds.extend(group.getBounds());
      });
    });
    return bounds;
  }

  getTreeNodes(): LayerTreeNode[] {
    return Array.from(this.groups.keys()).sort().map((featureType: string): LayerTreeNode => {
      const subTypeGroups: Map<string, L.FeatureGroup> = this.groups.get(featureType)!;
      const children: LayerTreeNode[] = Array.from(subTypeGroups.keys()).sort().map((subType: string): LayerTreeNode => ({
        key: subType,
        label: subType,
        count: this.countFeatures(featureType, subType),
        checked: !this.hidden.has(this.key(featureType, subType)),
        parentKey: featureType,
      }));
      const checkedCount: number = children.filter((child: LayerTreeNode): boolean => child.checked).length;
      return {
        key: featureType,
        label: featureType,
        count: children.reduce((sum: number, child: LayerTreeNode): number => sum + child.count, 0),
        checked: children.length > 0 && checkedCount === children.length,
        indeterminate: checkedCount > 0 && checkedCount < children.length,
        children,
      };
    });
  }

  /** Highlights the given hit's feature and reverts whatever was selected before. */
  selectFeature(hit: FeatureHit): void {
    this.clearSelection();
    const layer: L.Layer = hit.layer;
    if (layer instanceof L.Path) {
      const options: L.PathOptions = layer.options;
      if (options.fill) {
        this.selectedLayerOriginalStyle = { fillOpacity: options.fillOpacity };
        layer.setStyle({ fillOpacity: Math.min(1, (options.fillOpacity ?? 0) + SELECTION_OPACITY_BOOST) });
      } else {
        this.selectedLayerOriginalStyle = { opacity: options.opacity };
        layer.setStyle({ opacity: Math.min(1, (options.opacity ?? 0) + SELECTION_OPACITY_BOOST) });
      }
    } else if (layer instanceof L.Marker) {
      const iconKey: string = this.featureStyleService.resolveIconKey(hit.featureType, hit.feature.properties);
      const iconStyle: L.PathOptions = this.featureStyleService.resolveIconStyle(hit.featureType, hit.feature.properties);
      const boostedIcon: L.Icon | undefined = this.iconTemplateService.getIcon(iconKey, {
        ...iconStyle,
        fillOpacity: Math.min(1, (iconStyle.fillOpacity ?? 0) + SELECTION_OPACITY_BOOST),
      });
      if (boostedIcon) {
        this.selectedMarkerOriginalIcon = layer.getIcon();
        layer.setIcon(boostedIcon);
      }
    }
    this.selectedLayer = layer;
  }

  clearSelection(): void {
    if (this.selectedLayer instanceof L.Path && this.selectedLayerOriginalStyle) {
      this.selectedLayer.setStyle(this.selectedLayerOriginalStyle);
    } else if (this.selectedLayer instanceof L.Marker && this.selectedMarkerOriginalIcon) {
      this.selectedLayer.setIcon(this.selectedMarkerOriginalIcon);
    }
    this.selectedLayer = null;
    this.selectedLayerOriginalStyle = null;
    this.selectedMarkerOriginalIcon = undefined;
  }

  private setDatasetSubLayer(datasetId: number, featureType: string, subType: string, features: any[]): void {
    let subTypeGroups: Map<string, L.FeatureGroup> | undefined = this.groups.get(featureType);
    let subLayersByType: Map<string, Map<number, L.GeoJSON>> | undefined = this.datasetSubLayers.get(featureType);
    if (!subTypeGroups || !subLayersByType) {
      subTypeGroups = new Map();
      this.groups.set(featureType, subTypeGroups);
      subLayersByType = new Map();
      this.datasetSubLayers.set(featureType, subLayersByType);
    }

    let group: L.FeatureGroup | undefined = subTypeGroups.get(subType);
    let subLayers: Map<number, L.GeoJSON> | undefined = subLayersByType.get(subType);
    if (!group || !subLayers) {
      group = L.featureGroup();
      subTypeGroups.set(subType, group);
      subLayers = new Map();
      subLayersByType.set(subType, subLayers);
      if (this.hiddenFeatureTypes.has(featureType)) {
        this.hidden.add(this.key(featureType, subType));
      } else {
        group.addTo(this.map);
      }
    }

    let subLayer: L.GeoJSON | undefined = subLayers.get(datasetId);
    if (!subLayer) {
      subLayer = L.geoJSON(undefined, {
        style: (feature?: GeoJSON.Feature): L.PathOptions => {
          return this.featureStyleService.getPathOptions(featureType, feature?.properties);
        },
        pointToLayer: (feature: GeoJSON.Feature, latlng: L.LatLng): L.Layer => {
          const iconKey: string = this.featureStyleService.resolveIconKey(featureType, feature?.properties);
          const iconStyle: L.PathOptions = this.featureStyleService.resolveIconStyle(featureType, feature?.properties);
          const icon: L.Icon | undefined = this.iconTemplateService.getIcon(iconKey, iconStyle);
          return icon ? L.marker(latlng, { icon }) : L.circleMarker(latlng, { radius: 5, ...iconStyle });
        },
      });
      subLayers.set(datasetId, subLayer);
      group.addLayer(subLayer);
    } else {
      subLayer.clearLayers();
    }
    subLayer.addData({ type: 'FeatureCollection', features } as GeoJSON.FeatureCollection);
  }

  /** also emitted with an empty hits array for a click on empty map - callers decide what that means */
  private emitHits(e: L.LeafletMouseEvent): void {
    const hits: FeatureHit[] = this.hitTestAt(e.latlng);
    this.featureClickSubject.next({ hits, originalEvent: e.originalEvent, latlng: e.latlng });
  }

  /** Every visible feature whose rendered shape contains (or, for points, is near) latlng. */
  private hitTestAt(latlng: L.LatLng): FeatureHit[] {
    const layerPoint: L.Point = this.map.latLngToLayerPoint(latlng);
    const hits: FeatureHit[] = [];
    this.datasetSubLayers.forEach((subTypeMap: Map<string, Map<number, L.GeoJSON>>, featureType: string): void => {
      subTypeMap.forEach((datasetMap: Map<number, L.GeoJSON>, subType: string): void => {
        if (this.hidden.has(this.key(featureType, subType))) {
          return;
        }
        datasetMap.forEach((subLayer: L.GeoJSON): void => {
          subLayer.eachLayer((layer: L.Layer): void => {
            if (this.layerContainsPoint(layer, layerPoint)) {
              const feature: GeoJSON.Feature = (layer as L.Layer & { feature: GeoJSON.Feature }).feature;
              hits.push({ featureType, feature, layer });
            }
          });
        });
      });
    });
    return hits;
  }

  private layerContainsPoint(layer: L.Layer, layerPoint: L.Point): boolean {
    if (layer instanceof L.Marker) {
      const markerPoint: L.Point = this.map.latLngToLayerPoint(layer.getLatLng());
      return markerPoint.distanceTo(layerPoint) <= MARKER_HIT_TOLERANCE_PX;
    }
    // every L.Path subclass the Canvas renderer draws (CircleMarker/Circle/Polygon/Polyline)
    // implements this itself - it's the same check Leaflet's own Canvas._onClick relies on
    const containsPoint = (layer as unknown as { _containsPoint?: (p: L.Point) => boolean })._containsPoint;
    return typeof containsPoint === 'function' && containsPoint.call(layer, layerPoint);
  }

  private setVisibility(featureType: string, subType: string, checked: boolean): void {
    const key: string = this.key(featureType, subType);
    if (checked) {
      this.hidden.delete(key);
    } else {
      this.hidden.add(key);
    }
    const group: L.FeatureGroup | undefined = this.groups.get(featureType)?.get(subType);
    if (!group) {
      return;
    }
    if (checked && !this.map.hasLayer(group)) {
      group.addTo(this.map);
    } else if (!checked && this.map.hasLayer(group)) {
      this.map.removeLayer(group);
    }
  }

  private disposeSubType(featureType: string, subType: string): void {
    const subTypeGroups: Map<string, L.FeatureGroup> = this.groups.get(featureType)!;
    const group: L.FeatureGroup = subTypeGroups.get(subType)!;
    this.map.removeLayer(group);
    subTypeGroups.delete(subType);
    this.datasetSubLayers.get(featureType)!.delete(subType);
    this.hidden.delete(this.key(featureType, subType));
    if (subTypeGroups.size === 0) {
      this.groups.delete(featureType);
      this.datasetSubLayers.delete(featureType);
      this.hiddenFeatureTypes.delete(featureType);
    }
  }

  private countFeatures(featureType: string, subType: string): number {
    let count = 0;
    this.datasetSubLayers.get(featureType)?.get(subType)?.forEach((subLayer: L.GeoJSON): void => {
      count += subLayer.getLayers().length;
    });
    return count;
  }

  private groupFeaturesBySubType(featureCollection: any): Map<string, any[]> {
    const groups: Map<string, any[]> = new Map();
    (featureCollection?.features || []).forEach((feature: any): void => {
      const subType: string = feature?.properties?.type ?? UNSPECIFIED_SUB_TYPE;
      if (!groups.has(subType)) {
        groups.set(subType, []);
      }
      groups.get(subType)!.push(feature);
    });
    return groups;
  }

  private key(featureType: string, subType: string): string {
    return `${featureType}\u0000${subType}`;
  }

}
