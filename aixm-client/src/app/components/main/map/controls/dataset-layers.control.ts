import * as L from 'leaflet';
import { FeatureStyleService } from '../services/feature-style.service';

/**
 * Manages one Leaflet overlay layer per AIXM feature type (dataset layer name), each toggleable
 * from a Leaflet layers control, and swaps their contents in place on refresh. Each layer's
 * features are styled via FeatureStyleService, keyed by that same feature type.
 */
export class DatasetLayersControl {
  private readonly layersControl: L.Control.Layers;
  private readonly featureLayers: Map<string, L.GeoJSON> = new Map();

  constructor(
      private readonly map: L.Map,
      private readonly featureStyleService: FeatureStyleService
  ) {
    this.layersControl = L.control.layers().addTo(map);
  }

  apply(layersData: Record<string, any>): void {
    Object.entries(layersData || {}).forEach(([layerName, featureCollection]: [string, any]): void => {
      const featuresCount: number = featureCollection?.features?.length || 0;
      let layer: L.GeoJSON | undefined = this.featureLayers.get(layerName);
      if (!layer) {
        layer = L.geoJSON(undefined, {
          style: (feature?: GeoJSON.Feature): L.PathOptions => {
            return this.featureStyleService.getPathOptions(layerName, feature?.properties);
          },
          pointToLayer: (feature: GeoJSON.Feature, latlng: L.LatLng): L.Layer => {
            const pathOptions: L.PathOptions = this.featureStyleService.getPathOptions(layerName, feature?.properties);
            return L.circleMarker(latlng, { radius: 5, ...pathOptions });
          },
        });
        this.featureLayers.set(layerName, layer);
        layer.addTo(this.map);
      } else {
        layer.clearLayers();
        this.layersControl.removeLayer(layer);
      }
      layer.addData(featureCollection);
      this.layersControl.addOverlay(layer, `${layerName} (${featuresCount})`);
    });
  }

  getBounds(): L.LatLngBounds {
    const bounds: L.LatLngBounds = L.latLngBounds([]);
    this.featureLayers.forEach((layer: L.GeoJSON): void => {
      bounds.extend(layer.getBounds());
    });
    return bounds;
  }

}
