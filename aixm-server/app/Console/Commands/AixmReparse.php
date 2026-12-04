<?php

namespace App\Console\Commands;

use App\Jobs\ParseDataset;
use App\Models\Aixm\Dataset;
use Illuminate\Console\Command;

class AixmReparse extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'aixm:reparse {dataset?} {--validate}';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        $this->description = trans('console.aixm.reparse.description');
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $this->alert($this->description);

        if ($this->argument('dataset')) {
            $dataset = Dataset::find($this->argument('dataset'));
            if (! $dataset) {
                $this->error(trans('console.aixm.reparse.error.dataset_not_exists'));

                return;
            }
            $datasets = collect([$dataset]);
        } else {
            $datasets = Dataset::all();
            if ($datasets->isEmpty()) {
                $this->error(trans('console.aixm.reparse.error.no_datasets'));

                return;
            }
        }

        foreach ($datasets as $dataset) {
            $this->info('Dispatching re-parse for dataset '.$dataset->id.' ('.$dataset->name.')');
            ParseDataset::dispatch($dataset, $this->option('validate'));
        }

        $this->info(trans('console.aixm.reparse.info.done'));
    }
}
