import { CommonModule }                                                           from '@angular/common';
import { Component, inject, ChangeDetectionStrategy } from '@angular/core';
import { FormsModule }                    from '@angular/forms';
import { MatButtonModule }                                     from '@angular/material/button';
import { MatCardModule }           from '@angular/material/card';
import { MatDialog, MatDialogRef } from '@angular/material/dialog';
import { MatIconModule }           from '@angular/material/icon';
import { MtxGridColumn, MtxGridModule } from '@ng-matero/extensions/grid';
import { getTitle }                                                               from '../../../../helpers/utils';
import { ApiResponse }                           from '../../../../models/api-response';
import { Feature }                              from '../../../../models/aixm/feature';
import { HexToRgbAPipe }                                                          from '../../../../pipes/hex-to-rgb-a-pipe';
import { BackendApiService }                    from '../../../../services/backend-api.service';
import { BaseGridComponent } from '../../../common/base/base-grid.component';
import { ConfirmComponent }                                                       from '../../../common/dialogs/confirm/confirm.component';
import { AixmIconComponent }                                   from '../../../common/shared/aixm-icon/aixm-icon.component';
import { FeatureEditComponent } from '../feature-edit/feature-edit.component';

@Component({
  selector: 'app-features',
  imports: [
    CommonModule, FormsModule, MatButtonModule, MatIconModule, MtxGridModule, MatCardModule,
    AixmIconComponent, HexToRgbAPipe
  ],
  templateUrl: './features.component.html',
  styleUrl: './features.component.scss',
  changeDetection: ChangeDetectionStrategy.Eager,
  standalone: true
})
export class FeaturesComponent extends BaseGridComponent {
  private backendApiService = inject(BackendApiService);
  private matDialog = inject(MatDialog);

  url: string = 'aixm/features';
  override gridName = 'features';
  features: Feature[] = [];
  override defaultColumns: MtxGridColumn[] = [
    { header: 'Name', field: 'name', sortable: true },
    { header: 'Type', field: 'type', sortable: true },
    { header: 'Abbreviation', field: 'abbreviation', sortable: true },
/*    { header: 'Color', field: 'color', sortable: false },*/
    { header: 'Icon', field: 'icon', sortable: false },
    { header: 'Order', field: 'order', sortable: true },
    { header: 'Prefix', field: 'prefix', sortable: true },
    { header: 'Namespace', field: 'namespace', sortable: true },
    { header: 'Description', field: 'description', sortable: true },
    {
      header: 'Operations',
      field: 'operation',
      width: '100px',
      pinned: 'right',
      type: 'button',
      buttons: [
        {
          type: 'icon',
          icon: 'more_vert',
          tooltip: 'More actions',
          children: [
            {
              text: 'View',
              icon: 'visibility',
              class: 'menu-item-primary',
              click: (record: Feature): void => {
                this.edit(record, true);
              },
              iif: (record: Feature): boolean => {
                return !this.allowEdit(record);
              },
            },
            {
              text: 'Edit',
              icon: 'edit',
              class: 'menu-item-primary',
              click: (record: Feature): void => {
                this.edit(record);
              },
              iif: (record: Feature): boolean => {
                return this.allowEdit(record);
              },
            },
            {
              text: 'Delete',
              icon: 'delete',
              class: 'menu-item-warn',
              click: (record: Feature): void => {
                this.delete(record);
              },
              iif: (record: Feature): boolean => {
                return this.allowEdit(record);
              },
            },
          ],
        },
      ], sortable: false
    },
  ];

  override refresh(): void {
    this.loading = true;
    this.backendApiService.getData(this.url + '?' + this.getPageSearchUrl())
        .subscribe((data: ApiResponse): void => {
      this.storePageState(data);
      if (data.data) {
        this.features = data.data;
      }
      this.loading = false;
    });
  }

  add(): void {
    this.edit(new Feature());
  }

  edit(feature: Feature, disableForm: boolean = false): void {
    const dialogRef: MatDialogRef<FeatureEditComponent> = this.matDialog.open(FeatureEditComponent, {
      autoFocus: true,
      restoreFocus: false,
      disableClose: true,
      data: { feature: feature, disableForm:  disableForm}
    });
    dialogRef.afterClosed().subscribe((result: any): void => {
      if (result) {
        this.refresh();
      }
    });
  }

  delete(feature: Feature): void {
    const dialogRef: MatDialogRef<ConfirmComponent> = this.matDialog.open(ConfirmComponent, {
      autoFocus: true,
      restoreFocus: false,
      data: { title: getTitle(), message: 'Delete feature \''+feature.name+'\'?' }
    });
    dialogRef.afterClosed().subscribe(result => {
      if (result) {
        this.loading = true;
        this.backendApiService.deleteItem(this.url, feature.id).subscribe((data: ApiResponse): void => {
          this.loading = false;
          if (!data.error) {
            this.refresh();
          }
        });
      }
    });
  }

  // eslint-disable-next-line @typescript-eslint/no-unused-vars
  allowEdit(feature: Feature): boolean {
    return this.authService.User?.role === 'admin';
  }


}
