<?php

namespace App\Actions;

use App\Agent\Commands\CertIssue;
use App\Agent\Exceptions\AgentException;
use App\Models\AgentJob;
use App\Models\Certificate;
use App\Models\Site;
use Filament\Support\Exceptions\Halt;

/**
 * Submits cert.issue for the site's certificate row, marked issuing until the
 * outcome; a refusal puts the row back as it was.
 */
final class IssueCertificate
{
    public function __construct(private readonly SubmitAgentCommand $submit) {}

    public function run(Site $site): AgentJob
    {
        $certificate = $site->certificate ?? $site->certificate()->make();
        $previous = $certificate->exists ? $certificate->only(['status', 'last_error']) : null;
        $certificate->fill(['status' => Certificate::ISSUING, 'last_error' => null])->save();
        try {
            $job = $this->submit->run(new CertIssue($site->name), $certificate);
        } catch (AgentException|Halt $e) {
            $previous === null ? $certificate->delete() : $certificate->update($previous);

            throw $e;
        }
        $site->unsetRelation('certificate');

        return $job;
    }
}
