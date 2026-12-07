<?php

namespace SilverStripe\GridfieldQueuedExport\Api;

use SilverStripe\Admin\Api\ApiException;
use SilverStripe\Admin\Api\CollectionActionHandler;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Security\Member;
use Symbiote\QueuedJobs\Api\JobHandler;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\QueuedJobService;

/**
 * Queues an ApiExportJob for the class of the action entry and answers 202 with the job.
 */
class ExportHandler implements CollectionActionHandler
{
    public function handle(array $action, array $data, Member $member): HTTPResponse
    {
        $filter = $data['filter'] ?? [];
        if (!is_array($filter)) {
            throw new ApiException(422, 'validation_failed', 'The filter must be an object.', 'filter');
        }
        $job = Injector::inst()->create(ApiExportJob::class);
        $job->configure($action['classes'][0], $filter, $member);
        $id = QueuedJobService::singleton()->queueJob($job, null, $member->ID);
        $handler = Injector::inst()->get(JobHandler::class);
        $body = $handler->createBody(QueuedJobDescriptor::get()->byID($id));
        return HTTPResponse::create(json_encode($body, JSON_UNESCAPED_SLASHES), 202)
            ->addHeader('Content-Type', 'application/json')
            ->addHeader('Location', $body['links']['self']);
    }
}
