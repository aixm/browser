import { Component, EventEmitter, Input, OnInit, Output, inject, ChangeDetectionStrategy } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { MatCheckboxChange, MatCheckboxModule } from '@angular/material/checkbox';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { ApiResponse } from '../../../../models/api-response';
import { Dataset } from '../../../../models/aixm/dataset';
import { BackendApiService } from '../../../../services/backend-api.service';
import { HighlightParts } from '../layers-tree/layers-tree.component';

export interface DatasetToggleEvent {
  datasetId: number;
  active: boolean;
}

@Component({
  selector: 'app-datasets-panel',
  imports: [FormsModule, MatButtonModule, MatCardModule, MatCheckboxModule, MatFormFieldModule, MatIconModule, MatInputModule],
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
  searchTerm = '';

  ngOnInit(): void {
    this.backendApiService.getData('aixm/datasets?per_page=100').subscribe((response: ApiResponse): void => {
      this.datasets = response.data || [];
      const initial: Dataset | undefined = this.datasets.find((dataset: Dataset): boolean => dataset.id === this.initialDatasetId);
      if (initial) {
        initial.checked = true;
      }
    });
  }

  get filteredDatasets(): Dataset[] {
    if (!this.searchTerm) {
      return this.datasets;
    }
    return this.datasets.filter((dataset: Dataset): boolean => this.matches(dataset.name));
  }

  highlight(label: string | undefined): HighlightParts | null {
    if (!this.searchTerm || !label) {
      return null;
    }
    const index: number = label.toLowerCase().indexOf(this.searchTerm.toLowerCase());
    if (index < 0) {
      return null;
    }
    return {
      pre: label.slice(0, index),
      match: label.slice(index, index + this.searchTerm.length),
      post: label.slice(index + this.searchTerm.length),
    };
  }

  onToggle(dataset: Dataset, change: MatCheckboxChange): void {
    dataset.checked = change.checked;
    this.datasetToggled.emit({ datasetId: dataset.id!, active: change.checked });
  }

  private matches(label: string | undefined): boolean {
    return !!label?.toLowerCase().includes(this.searchTerm.toLowerCase());
  }

}
