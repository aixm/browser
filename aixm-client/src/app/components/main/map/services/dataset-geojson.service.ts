import { Injectable, inject } from '@angular/core';
import { map, Observable } from 'rxjs';
import { ApiResponse } from '../../../../models/api-response';
import { BackendApiService } from '../../../../services/backend-api.service';

@Injectable({
  providedIn: 'root'
})
export class DatasetGeoJsonService {
  private backendApiService = inject(BackendApiService);

  private url: string = 'aixm/datasets';

  /**
   * Fetch a dataset's features grouped by layer (feature type), as GeoJSON FeatureCollections.
   * @param datasetId
   * @param bbox minLon,minLat,maxLon,maxLat — when given, scopes the result to the viewport.
   */
  getGeoJson(datasetId: number, bbox?: string): Observable<Record<string, any>> {
    const bboxParam: string = bbox ? `?bbox=${bbox}` : '';
    return this.backendApiService.getData(`${this.url}/${datasetId}/geojson${bboxParam}`).pipe(
        map((response: ApiResponse) => response.data || {})
    );
  }

}
