<?php

namespace SilverStripe\GridfieldQueuedExport\Api;

use League\Csv\Writer;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;
use Symbiote\QueuedJobs\Api\ResultFileJob;
use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJob;

/**
 * Writes the summary fields of the records of one class, as the starting member, to a CSV file in steps of 100 rows.
 * GenerateCSVJob is not reused because it rebuilds a GridField by running a request through Director::test().
 */
class ApiExportJob extends AbstractQueuedJob implements ResultFileJob
{
    private const ROWS_PER_STEP = 100;

    public function configure(string $className, array $filter, Member $member): static
    {
        $this->ClassName = $className;
        $this->Filter = $filter;
        $this->MemberID = (string) $member->ID;
        // A random value, because queueJob() returns the existing job of the same signature
        $this->Token = bin2hex(random_bytes(16));
        $count = Versioned::withVersionedMode(function () {
            Versioned::set_stage(Versioned::DRAFT);
            return $this->readList()->count();
        });
        $this->totalSteps = max(1, (int) ceil($count / ApiExportJob::ROWS_PER_STEP));
        return $this;
    }

    public function getTitle()
    {
        return 'Export ' . $this->ClassName . ' to CSV';
    }

    public function getJobType()
    {
        return QueuedJob::QUEUED;
    }

    public function getSignature()
    {
        return md5(static::class . $this->Token);
    }

    public function getResultPath(string $signature): string
    {
        return ASSETS_PATH . "/.exports/$signature/export.csv";
    }

    public function getResultContentType(): string
    {
        return 'text/csv';
    }

    public function process()
    {
        $path = $this->getResultPath($this->getSignature());
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0770, true);
        }
        $writer = Writer::from($path, $this->currentStep === 0 ? 'w' : 'a');
        $member = Member::get()->byID($this->MemberID);
        $singleton = DataObject::singleton($this->ClassName);
        if ($this->currentStep === 0) {
            $writer->insertOne(array_values($singleton->summaryFields()));
        }
        $records = $this->readList()->limit(
            ApiExportJob::ROWS_PER_STEP,
            $this->currentStep * ApiExportJob::ROWS_PER_STEP
        );
        Versioned::withVersionedMode(function () use ($writer, $records, $member, $singleton) {
            Versioned::set_stage(Versioned::DRAFT);
            foreach ($records as $record) {
                if (!$record->canView($member)) {
                    continue;
                }
                $row = [];
                foreach (array_keys($singleton->summaryFields()) as $name) {
                    $row[] = (string) $record->relField($name);
                }
                $writer->insertOne($row);
            }
        });
        $this->currentStep++;
        $this->isComplete = $this->currentStep >= $this->totalSteps;
    }

    private function readList(): DataList
    {
        $schema = DataObject::getSchema();
        $filter = array_filter(
            (array) $this->Filter,
            fn ($value, $name) => is_string($name) && $schema->fieldSpec($this->ClassName, $name),
            ARRAY_FILTER_USE_BOTH
        );
        return DataObject::get($this->ClassName)->filter($filter)->sort('ID');
    }
}
