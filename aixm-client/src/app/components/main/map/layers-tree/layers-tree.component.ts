import { Component, EventEmitter, Input, Output, ChangeDetectionStrategy } from '@angular/core';
import { NestedTreeControl } from '@angular/cdk/tree';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { MatCheckboxChange, MatCheckboxModule } from '@angular/material/checkbox';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { MatTreeModule, MatTreeNestedDataSource } from '@angular/material/tree';
import { LayerTreeNode } from '../controls/feature-type-layers.control';

export interface LayerToggleEvent {
  featureType: string;
  subType: string | null;
  checked: boolean;
}

export interface HighlightParts {
  pre: string;
  match: string;
  post: string;
}

@Component({
  selector: 'app-layers-tree',
  imports: [FormsModule, MatButtonModule, MatCardModule, MatCheckboxModule, MatFormFieldModule, MatIconModule, MatInputModule, MatTreeModule],
  templateUrl: './layers-tree.component.html',
  styleUrl: './layers-tree.component.scss',
  changeDetection: ChangeDetectionStrategy.Eager
})
export class LayersTreeComponent {
  @Output() layerToggled = new EventEmitter<LayerToggleEvent>();

  @Input() set nodes(value: LayerTreeNode[]) {
    this.dataSource.data = value || [];
  }

  expanded = false;
  searchTerm = '';

  // trackBy keyed by node.key, not object identity - getTreeNodes() rebuilds fresh node
  // objects on every refresh, and without this the tree control's expanded-state set would
  // lose track of them (making every toggle/refresh collapse the whole tree)
  treeControl = new NestedTreeControl<LayerTreeNode, string>(
      (node: LayerTreeNode): LayerTreeNode[] => node.children ?? [],
      { trackBy: (node: LayerTreeNode): string => node.key }
  );
  dataSource = new MatTreeNestedDataSource<LayerTreeNode>();

  hasChild = (_: number, node: LayerTreeNode): boolean => !!node.children?.length;

  onSearchChange(): void {
    if (!this.searchTerm) {
      return;
    }
    this.dataSource.data.forEach((node: LayerTreeNode): void => {
      if (this.nodeMatchesSearch(node)) {
        this.treeControl.expand(node);
      }
    });
  }

  /** a feature type matches if its own label matches, or any of its sub-types do */
  nodeMatchesSearch(node: LayerTreeNode): boolean {
    if (!this.searchTerm) {
      return true;
    }
    return this.matches(node.label) || (node.children ?? []).some((child: LayerTreeNode): boolean => this.matches(child.label));
  }

  childMatchesSearch(child: LayerTreeNode): boolean {
    return !this.searchTerm || this.matches(child.label);
  }

  highlight(label: string): HighlightParts | null {
    if (!this.searchTerm) {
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

  onToggle(node: LayerTreeNode, change: MatCheckboxChange): void {
    if (node.children) {
      this.layerToggled.emit({ featureType: node.key, subType: null, checked: change.checked });
    } else {
      this.layerToggled.emit({ featureType: node.parentKey!, subType: node.key, checked: change.checked });
    }
  }

  private matches(label: string): boolean {
    return label.toLowerCase().includes(this.searchTerm.toLowerCase());
  }

}
