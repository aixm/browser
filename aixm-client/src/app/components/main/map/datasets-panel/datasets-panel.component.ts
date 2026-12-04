import { Component, EventEmitter, Input, OnInit, Output, inject, ChangeDetectionStrategy } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { MatCheckboxChange, MatCheckboxModule } from '@angular/material/checkbox';
import { MatIconModule } from '@angular/material/icon';
import { ApiResponse } from '../../../../models/api-response';
import { Dataset } from '../../../../models/aixm/dataset';
import { BackendApiService } from '../../../../services/backend-api.service';

export interface DatasetToggleEvent {
  datasetId: number;
  active: boolean;
}

@Component({
  selector: 'app-datasets-panel',
  imports: [MatButtonModule, MatCardModule, MatCheckboxModule, MatIconModule],
  templateUrl: './datasets-panel.component.html',
  styleUrl: './datasets-panel.component.scss',
  changeDetection: ChangeDetectionStrategy.Eager
})
export class DatasetsPanelComponent implements OnInit {
  private backendApiService = inject(BackendApiService);

  /** pre-checked on load, e.g. the dataset id passed via the map route's query param */
  @Input() initialDatasetId: number | null = null;
  @Output() datasetToggled = new EventEmitter<DatasetToggleEvent>();

  datasets: Dataset[] = [];
  expanded = false;

  ngOnInit(): void {
    this.backendApiService.getData('aixm/datasets?per_page=100').subscribe((response: ApiResponse): void => {
      this.datasets = response.data || [];
      const initial: Dataset | undefined = this.datasets.find((dataset: Dataset): boolean => dataset.id === this.initialDatasetId);
      if (initial) {
        initial.checked = true;
      }
    });
  }

  onToggle(dataset: Dataset, change: MatCheckboxChange): void {
    dataset.checked = change.checked;
    this.datasetToggled.emit({ datasetId: dataset.id!, active: change.checked });
  }

}
