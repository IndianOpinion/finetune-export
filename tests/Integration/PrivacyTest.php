<?php

declare(strict_types=1);

namespace IndianOpinion\FinetuneExport\Tests\Integration;

use IndianOpinion\FinetuneExport\Admin\Privacy;
use IndianOpinion\FinetuneExport\Jobs\Job;
use IndianOpinion\FinetuneExport\Plugin;
use IndianOpinion\FinetuneExport\Tests\TestCase;

/**
 * Issue #25: personal data exporter and eraser for job records.
 */
final class PrivacyTest extends TestCase
{
    private Plugin $plugin;
    private Privacy $privacy;

    protected function setUp(): void
    {
        parent::setUp();
        \WpStub::addUser(1, 'Admin', [Plugin::CAP_RUN, Plugin::CAP_SENSITIVE], '', [], 'admin@example.org');
        \WpStub::addUser(2, 'Editor', [Plugin::CAP_RUN], '', [], 'editor@example.org');
        \WpStub::addPost(['ID' => 1, 'post_content' => '<p>Story.</p>']);
        $this->plugin = $this->plugin();
        $this->privacy = new Privacy($this->plugin);
    }

    private function job(int $createdBy): Job
    {
        $exporter = $this->plugin->exporter();
        return $exporter->runForeground($exporter->start($this->profile(), $createdBy)->id);
    }

    public function testRegisteredWithCore(): void
    {
        $this->plugin->register();
        $exporters = apply_filters('wp_privacy_personal_data_exporters', []);
        $erasers = apply_filters('wp_privacy_personal_data_erasers', []);
        self::assertIsCallable($exporters[Privacy::EXPORTER]['callback'] ?? null);
        self::assertIsCallable($erasers[Privacy::EXPORTER]['callback'] ?? null);
    }

    public function testExportListsTheUsersJobsOnly(): void
    {
        $own = $this->job(2);
        $other = $this->job(1);
        add_filter('finetune_export_log_download_ip', static fn (): bool => true);
        $this->plugin->links()->issue($other->id, 2, 3600);
        $job = $this->jobs->find($other->id);
        self::assertNotNull($job);
        $job->addDownload(['at' => $this->clock->now(), 'user' => 2, 'outcome' => 'success', 'ip' => '192.0.2.7']);
        $this->jobs->save($job);
        $untouched = $this->job(1);

        $result = $this->privacy->export('editor@example.org');
        self::assertTrue($result['done']);
        $ids = array_column($result['data'], 'item_id');
        self::assertSame(['finetune-export-job-' . $other->id, 'finetune-export-job-' . $own->id], $ids);
        $flat = json_encode($result['data']);
        self::assertStringContainsString('link_issued', (string) $flat);
        self::assertStringContainsString('192.0.2.7', (string) $flat);
        self::assertStringNotContainsString('finetune-export-job-' . $untouched->id, (string) $flat);

        self::assertSame(['data' => [], 'done' => true], $this->privacy->export('nobody@example.org'));
    }

    public function testEraseAnonymisesEveryReference(): void
    {
        $own = $this->job(2);
        $other = $this->job(1);
        $this->plugin->links()->issue($other->id, 2, 3600);
        $this->plugin->links()->issue($other->id, 1, 3600);
        $job = $this->jobs->find($other->id);
        self::assertNotNull($job);
        $job->addDownload(['at' => $this->clock->now(), 'user' => 2, 'outcome' => 'success', 'ip' => '192.0.2.7']);
        $job->addDownload(['at' => $this->clock->now(), 'user' => 1, 'outcome' => 'success', 'ip' => '198.51.100.9']);
        $this->jobs->save($job);

        $result = $this->privacy->erase('editor@example.org');
        self::assertTrue($result['items_removed']);
        self::assertFalse($result['items_retained']);
        self::assertTrue($result['done']);

        $own = $this->jobs->find($own->id);
        $other = $this->jobs->find($other->id);
        self::assertNotNull($own);
        self::assertNotNull($other);
        self::assertSame(0, $own->createdBy, 'the record stays, without the user');
        self::assertFalse(Privacy::mentions($own, 2));
        self::assertFalse(Privacy::mentions($other, 2));
        self::assertSame(1, $other->createdBy);
        self::assertSame([1], array_values(array_unique(array_column($other->links, 'user'))), 'only their links are revoked');
        self::assertSame(['198.51.100.9'], array_values(array_column($other->downloads, 'ip')));
        self::assertSame(Job::COMPLETE, $own->state);

        $again = $this->privacy->erase('editor@example.org');
        self::assertFalse($again['items_removed']);
        self::assertSame([], $this->privacy->export('editor@example.org')['data']);
    }

    public function testEraseCanRetainAsAuditTrail(): void
    {
        $own = $this->job(2);
        add_filter('finetune_export_privacy_erase', static fn (): bool => false);
        $result = $this->privacy->erase('editor@example.org');
        self::assertFalse($result['items_removed']);
        self::assertTrue($result['items_retained']);
        self::assertCount(1, $result['messages']);
        self::assertSame(2, $this->jobs->find($own->id)?->createdBy);
    }

    public function testPaging(): void
    {
        for ($i = 0; $i < Privacy::PER_PAGE + 3; $i++) {
            $this->jobs->insert($this->newJob(2));
        }
        $first = $this->privacy->export('editor@example.org', 1);
        self::assertFalse($first['done']);
        self::assertCount(Privacy::PER_PAGE, $first['data']);
        $second = $this->privacy->export('editor@example.org', 2);
        self::assertTrue($second['done']);
        self::assertCount(3, $second['data']);

        self::assertFalse($this->privacy->erase('editor@example.org', 1)['done']);
        self::assertTrue($this->privacy->erase('editor@example.org', 2)['done']);
        foreach ($this->jobs->all(100) as $job) {
            self::assertSame(0, $job->createdBy);
        }
    }

    private function newJob(int $createdBy): Job
    {
        $job = new Job();
        $job->createdBy = $createdBy;
        $job->createdAt = $this->clock->now();
        return $job;
    }
}
