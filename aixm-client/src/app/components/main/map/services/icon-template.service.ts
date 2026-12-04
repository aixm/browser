import { Injectable, inject } from '@angular/core';
import * as L from 'leaflet';
import { map, Observable, shareReplay, tap } from 'rxjs';
import { ApiResponse } from '../../../../models/api-response';
import { BackendApiService } from '../../../../services/backend-api.service';

/** icon key used when neither the resolved key nor 'default' has a template */
const FALLBACK_ICON_KEY = 'default';
const ICON_SIZE_PX = 24;

interface IconDefaults {
  fill?: string;
  stroke?: string;
  fillOpacity?: number;
  strokeWidth?: number;
}

interface IconTemplateDef {
  svg: string;
  isDynamic: boolean;
  defaults?: IconDefaults;
}

/**
 * Resolves point-feature icons, loaded from the backend (aixm/icon-templates — shared
 * defaults merged with the current user's own overrides). Static templates render as-is;
 * dynamic templates have {{FILL}}/{{STROKE}}/{{FILL_OPACITY}}/{{STROKE_WIDTH}} placeholders
 * replaced with resolved style values before being rendered. Ported from the LuciadRIA-based
 * sibling project (eurocontrol-nm-idl-aro-pib-map).
 */
@Injectable({
  providedIn: 'root'
})
export class IconTemplateService {
  private backendApiService = inject(BackendApiService);

  private templates: Record<string, IconTemplateDef> = {};
  private load$?: Observable<void>;
  private iconCache = new Map<string, L.Icon>();

  load(): Observable<void> {
    if (!this.load$) {
      this.load$ = this.backendApiService.getDataRaw('aixm/icon-templates').pipe(
          tap((response: ApiResponse): void => {
            this.templates = response.data || {};
          }),
          map((): void => undefined),
          shareReplay(1)
      );
    }
    return this.load$;
  }

  getIcon(iconKey: string, style: L.PathOptions): L.Icon | undefined {
    const template: IconTemplateDef | undefined = this.templates[iconKey] || this.templates[FALLBACK_ICON_KEY];
    if (!template) {
      return undefined;
    }

    const cacheKey = template.isDynamic
        ? `${iconKey}|${style.fillColor}|${style.fillOpacity}|${style.color}|${style.weight}`
        : iconKey;

    let icon: L.Icon | undefined = this.iconCache.get(cacheKey);
    if (!icon) {
      const svg: string = template.isDynamic ? this.applyStyle(template, style) : template.svg;
      const dataUri = 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(svg);
      icon = L.icon({
        iconUrl: dataUri,
        iconSize: [ICON_SIZE_PX, ICON_SIZE_PX],
        iconAnchor: [ICON_SIZE_PX / 2, ICON_SIZE_PX / 2],
      });
      this.iconCache.set(cacheKey, icon);
    }
    return icon;
  }

  private applyStyle(template: IconTemplateDef, style: L.PathOptions): string {
    const defaults: IconDefaults = template.defaults || {};
    const fill: string = style.fillColor ?? defaults.fill ?? 'none';
    const fillOpacity: number = style.fillOpacity ?? defaults.fillOpacity ?? 1;
    const stroke: string = style.color ?? defaults.stroke ?? 'none';
    const strokeWidth: number = style.weight ?? defaults.strokeWidth ?? 1;

    return template.svg
        .replaceAll('{{FILL}}', fill)
        .replaceAll('{{FILL_OPACITY}}', String(fillOpacity))
        .replaceAll('{{STROKE}}', stroke)
        .replaceAll('{{STROKE_WIDTH}}', String(strokeWidth));
  }

}
