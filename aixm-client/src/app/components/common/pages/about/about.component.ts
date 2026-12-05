import { Component, ChangeDetectionStrategy }                                                                              from '@angular/core';
import {
  MatExpansionPanel, MatExpansionPanelDescription, MatExpansionPanelHeader, MatExpansionPanelTitle,
} from '@angular/material/expansion';
import { getTitle }                                                                               from '../../../../helpers/utils';

interface ChangelogEntry {
  version: string;
  date: string;
  items: string[];
}

@Component({
    selector: 'app-about',
    imports: [
        MatExpansionPanel,
        MatExpansionPanelHeader,
        MatExpansionPanelDescription,
        MatExpansionPanelTitle,
    ],
    templateUrl: './about.component.html',
    changeDetection: ChangeDetectionStrategy.Eager,
    styleUrl: './about.component.scss'
})
export class AboutComponent {

  protected readonly getTitle = getTitle;

  readonly changelog: ChangelogEntry[] = [
    {
      version: 'v1.0.11',
      date: '05.12.2026',
      items: [
        'Move sorting and pagination to the backend.',
        'Save data grids settings.',
      ],
    },
    {
      version: 'v1.0.10',
      date: '04.12.2026',
      items: [
        'Add an interactive Map view: browse a dataset\'s features on a map, grouped into a searchable layer tree with per-feature-type visibility toggles.',
        'Improve map performance on large datasets (canvas rendering, viewport-scoped loading).',
        'Change application icon).',
      ],
    },
    {
      version: 'v1.0.9',
      date: '27.09.2026',
      items: [
        'Add user\'s display name.',
        'Update Nginx proxy to v1.30.5.',
        'Update frontend and backend libraries (Angular v22, Laravel v13).',
        'Upgrade frontend Node to v24.15.0.',
        'Upgrade backend PHP to v8.5.',
      ],
    },
    {
      version: 'v1.0.8',
      date: '17.06.2025',
      items: [
        'Update frontend libraries (Angular v20).',
        'Resolve security vulnerability in backend libraries.',
        'Upgrade frontend Node to v22.16.0.',
      ],
    },
    {
      version: 'v1.0.7',
      date: '09.03.2025',
      items: [
        'Update Nginx proxy to v1.27.4.',
        'Update frontend and backend libraries (Angular v19.2, Laravel v12).',
        'Upgrade frontend Node to v22.14.0.',
      ],
    },
    {
      version: 'v1.0.6',
      date: '14.11.2024',
      items: [
        'AIXM Event extension was added. Now additional features and objects from Event extension are parsed and visualized.',
        'Links for combined layouts were added to dataset grid.',
        'Update frontend libraries (Angular v18.2.13).',
        'Resolve security vulnerability in backend libraries.',
        'Several fixes and improvements.',
      ],
    },
    {
      version: 'v1.0.5',
      date: '22.10.2024',
      items: [
        'Update Nginx proxy to v1.26.2.',
        'Update frontend and backend libraries (Angular v18.2.8, Laravel v11).',
        'Upgrade frontend Node to v22.8.0.',
        'Upgrade backend PHP to v8.2.',
      ],
    },
  ];

}
