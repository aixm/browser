import { Injectable, inject } from '@angular/core';
import * as L from 'leaflet';
import { map, Observable, shareReplay, tap } from 'rxjs';
import { ApiResponse } from '../../../../models/api-response';
import { BackendApiService } from '../../../../services/backend-api.service';

/** sentinel feature type for the fallback style, not tied to a particular AIXM feature */
const DEFAULT_FEATURE_TYPE = 'Default';
/** sentinel icon key for a feature type with no icon configured */
const DEFAULT_ICON_KEY = 'default';

interface StrokeStyle {
  color: string;
  opacity?: number;
  width?: number;
}

interface FillStyle {
  color: string;
  opacity?: number;
}

interface GeometryStyle {
  fill?: FillStyle;
  stroke?: StrokeStyle;
}

export interface TooltipRow {
  label: string;
  property: string;
  format?: string;
  referenceProperty?: string;
}

export interface TooltipDef {
  title: string;
  rows: TooltipRow[];
}

interface FeatureStyleDef {
  featureType: string;
  tooltip?: TooltipDef;
  defaultStyle?: GeometryStyle;
  propertyStyles?: Record<string, Record<string, GeometryStyle>>;
  defaultIcon?: string;
  propertyIcons?: Record<string, Record<string, string>>;
  iconStyle?: GeometryStyle;
  clustering?: boolean;
}

/**
 * Resolves per-feature-type (and per-property-value) fill/stroke styling and point-icon
 * selection, loaded from the backend (aixm/feature-styles — shared defaults merged with
 * the current user's own overrides). Styling rules themselves are a port of the ones used
 * by the LuciadRIA-based sibling project (eurocontrol-nm-idl-aro-pib-map), adapted to Leaflet.
 */
@Injectable({
  providedIn: 'root'
})
export class FeatureStyleService {
  private backendApiService = inject(BackendApiService);

  private styles: Record<string, FeatureStyleDef> = {};
  private load$?: Observable<void>;

  load(): Observable<void> {
    if (!this.load$) {
      this.load$ = this.backendApiService.getDataRaw('aixm/feature-styles').pipe(
          tap((response: ApiResponse): void => {
            this.styles = response.data || {};
          }),
          map((): void => undefined),
          shareReplay(1)
      );
    }
    return this.load$;
  }

  getPathOptions(featureType: string, properties?: Record<string, any> | null): L.PathOptions {
    const style: GeometryStyle = this.resolveStyle(featureType, properties || {});
    return this.toPathOptions(style);
  }

  /**
   * The icon key to render for a point feature of this type: a propertyIcons match
   * (e.g. a boolean "lighted" property picking a different icon) wins over defaultIcon.
   */
  resolveIconKey(featureType: string, properties?: Record<string, any> | null): string {
    const def: FeatureStyleDef | undefined = this.styles[featureType] || this.styles[DEFAULT_FEATURE_TYPE];
    const propertyIcons = def?.propertyIcons;
    if (propertyIcons && properties) {
      for (const propName of Object.keys(propertyIcons)) {
        const propValue: any = properties[propName];
        const iconKey: string | undefined = propValue != null ? propertyIcons[propName][propValue] : undefined;
        if (iconKey) {
          return iconKey;
        }
      }
    }
    return def?.defaultIcon || DEFAULT_ICON_KEY;
  }

  /** The title/row template to render a clicked feature's properties with, if one is configured. */
  getTooltip(featureType: string): TooltipDef | undefined {
    const def: FeatureStyleDef | undefined = this.styles[featureType] || this.styles[DEFAULT_FEATURE_TYPE];
    return def?.tooltip;
  }

  /** Fill/stroke to recolor a dynamic icon template with: iconStyle layered over defaultStyle, then propertyStyles. */
  resolveIconStyle(featureType: string, properties?: Record<string, any> | null): L.PathOptions {
    const def: FeatureStyleDef | undefined = this.styles[featureType] || this.styles[DEFAULT_FEATURE_TYPE];
    let style: GeometryStyle = def?.defaultStyle || {};
    if (def?.iconStyle) {
      style = this.mergeStyle(style, def.iconStyle);
    }
    style = this.applyPropertyStyles(style, def?.propertyStyles, properties || {});
    return this.toPathOptions(style);
  }

  private resolveStyle(featureType: string, properties: Record<string, any>): GeometryStyle {
    const def: FeatureStyleDef | undefined = this.styles[featureType] || this.styles[DEFAULT_FEATURE_TYPE];
    if (!def) {
      return {};
    }
    return this.applyPropertyStyles(def.defaultStyle || {}, def.propertyStyles, properties);
  }

  private applyPropertyStyles(
      style: GeometryStyle,
      propertyStyles: Record<string, Record<string, GeometryStyle>> | undefined,
      properties: Record<string, any>
  ): GeometryStyle {
    if (!propertyStyles) {
      return style;
    }
    let result: GeometryStyle = style;
    Object.keys(propertyStyles).forEach((propName: string): void => {
      const propValue: any = properties[propName];
      const override: GeometryStyle | undefined = propValue != null ? propertyStyles[propName][propValue] : undefined;
      if (override) {
        result = this.mergeStyle(result, override);
      }
    });
    return result;
  }

  private mergeStyle(base: GeometryStyle, override: GeometryStyle): GeometryStyle {
    return {
      fill: (base.fill || override.fill) ? { ...base.fill, ...override.fill } as FillStyle : undefined,
      stroke: (base.stroke || override.stroke) ? { ...base.stroke, ...override.stroke } as StrokeStyle : undefined,
    };
  }

  private toPathOptions(style: GeometryStyle): L.PathOptions {
    const options: L.PathOptions = {};
    if (style.stroke) {
      options.stroke = true;
      options.color = style.stroke.color;
      options.weight = style.stroke.width ?? 1;
      options.opacity = style.stroke.opacity ?? 1;
    } else {
      options.stroke = false;
    }
    if (style.fill) {
      options.fill = true;
      options.fillColor = style.fill.color;
      options.fillOpacity = style.fill.opacity ?? 0.2;
    } else {
      options.fill = false;
    }
    return options;
  }

}
