<?php

namespace Tests\Feature;

use App\Http\Controllers\CompanyController;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CompanyLogoTest extends TestCase
{
    public function test_upload_stores_the_same_key_in_the_bucket_and_on_the_company(): void
    {
        config(['app.object_storage_method' => 'default', 'filesystems.default' => 'private']);
        $disk = Storage::fake('private');
        $company = $this->partialMock(Company::class);
        $company->id = 42;
        $company->exists = true;
        $company->shouldReceive('save')->once()->andReturn(true);
        $request = new Request(files: ['file' => UploadedFile::fake()->create('logo.png')]);

        (new CompanyController)->uploadLogo($company, $request);

        $this->assertMatchesRegularExpression('#^company/42/logo/\d+_logo\.png$#', $company->logo_url);
        $disk->assertExists($company->logo_url);
    }

    public function test_legacy_and_new_logo_paths_are_signed_with_the_uploaded_key(): void
    {
        config([
            'app.object_storage_method' => 'default',
            'filesystems.default' => 'private',
            'filesystems.storage_path_prefix' => 'tickets',
            'filesystems.disks.private' => [
                'driver' => 's3',
                'key' => 'test-key',
                'secret' => 'test-secret',
                'region' => 'us-east-1',
                'bucket' => 'test-bucket',
                'endpoint' => 'https://storage.example.test',
                'use_path_style_endpoint' => true,
            ],
        ]);

        foreach (['company/42/logo//logo azienda.png', 'company/42/logo/logo azienda.png'] as $path) {
            $company = new Company(['logo_url' => $path]);
            $url = $company->temporaryLogoUrl();

            $this->assertSame('/test-bucket/company/42/logo/logo%20azienda.png', parse_url($url, PHP_URL_PATH));
            $this->assertStringContainsString('X-Amz-Signature=', parse_url($url, PHP_URL_QUERY));
        }
    }
}
