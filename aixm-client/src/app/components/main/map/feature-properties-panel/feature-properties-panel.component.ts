import { Component, EventEmitter, Input, Output, ChangeDetectionStrategy } from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { MatIconModule } from '@angular/material/icon';
import { TooltipDef, TooltipRow } from '../services/feature-style.service';

export interface FeatureSelection {
  featureType: string;
  properties: Record<string, any>;
  tooltip?: TooltipDef;
}

interface PropertyRow {
  label: string;
  value: string;
}

@Component({
  selector: 'app-feature-properties-panel',
  imports: [MatButtonModule, MatCardModule, MatIconModule],
  templateUrl: './feature-properties-panel.component.html',
  styleUrl: './feature-properties-panel.component.scss',
  changeDetection: ChangeDetectionStrategy.Eager
})
export class FeaturePropertiesPanelComponent {
  @Input() selection: FeatureSelection | null = null;
  @Output() closed = new EventEmitter<void>();

  get title(): string {
    if (!this.selection) {
      return '';
    }
    const template: string = this.selection.tooltip?.title || this.selection.featureType;
    return this.interpolate(template, this.selection.properties);
  }

  /** only rows with an actual resolved value - no placeholders for missing/empty properties */
  get rows(): PropertyRow[] {
    if (!this.selection?.tooltip?.rows) {
      return [];
    }
    const rows: PropertyRow[] = [];
    this.selection.tooltip.rows.forEach((row): void => {
      const value: string | null = this.formatRowValue(row);
      if (value !== null) {
        rows.push({ label: row.label, value });
      }
    });
    return rows;
  }

  onClose(): void {
    this.closed.emit();
  }

  /** the row's value, combined with its uom/reference sibling per TooltipRow.format, if any */
  private formatRowValue(row: TooltipRow): string | null {
    const value: string | null = this.propertyValue(row.property);
    if (value === null) {
      return null;
    }
    switch (row.format) {
      case 'measure': {
        const uom: string | null = this.propertyValue(`${row.property}Uom`);
        return uom ? `${value} ${uom}` : value;
      }
      case 'limit': {
        const reference: string | null = row.referenceProperty ? this.propertyValue(row.referenceProperty) : null;
        return reference ? `${value} ${reference}` : value;
      }
      case 'yesno':
        return /^(true|1|yes)$/i.test(value) ? 'Yes' : 'No';
      default:
        return value;
    }
  }

  private propertyValue(propertyName: string): string | null {
    const value: any = this.selection?.properties?.[propertyName];
    if (value == null) {
      return null;
    }
    const stringValue: string = String(value).trim();
    return stringValue.length > 0 ? stringValue : null;
  }

  private interpolate(template: string, properties: Record<string, any>): string {
    return template.replace(/\{\{(\w+)\}\}/g, (_match: string, propertyName: string): string => {
      const value: any = properties[propertyName];
      return value != null ? String(value) : '';
    });
  }

}
