<?php

namespace Tests\Feature\Access;

use App\Models\LALog;
use App\Models\Upload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\Concerns\ActsAsRoles;
use Tests\TestCase;

/**
 * Upload, rename, caption, publish and delete files in the Uploads manager, as every role.
 */
class UploadActionsTest extends TestCase
{
    use ActsAsRoles;

    /**
     * Files in storage/uploads before the test, to remove what the test adds.
     *
     * @var array<int, string>
     */
    protected $filesBefore = [];

    /**
     * Files in storage/thumbnails before the test.
     *
     * @var array<int, \SplFileInfo>
     */
    protected $thumbnailsBefore = [];

    /**
     * Fresh DB with one user per role.
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:refresh');
        $this->artisan('db:seed --class=LaraAdminSeeder');
        $this->createRoleUsers();
        $this->filesBefore = File::files(storage_path('uploads'));
        File::ensureDirectoryExists(storage_path('thumbnails'));
        $this->thumbnailsBefore = File::files(storage_path('thumbnails'));
    }

    /**
     * Remove uploaded files.
     *
     * @return void
     */
    public function tearDown(): void
    {
        foreach (['uploads' => $this->filesBefore, 'thumbnails' => $this->thumbnailsBefore] as $folder => $files) {
            $before = array_map(fn ($file) => $file->getPathname(), $files);
            foreach (File::files(storage_path($folder)) as $file) {
                if (! in_array($file->getPathname(), $before, true)) {
                    File::delete($file->getPathname());
                }
            }
        }
        File::deleteDirectory(storage_path('uploads/public'));

        parent::tearDown();
    }

    /**
     * The manager role uploads and manages its own files; read-only roles cannot; nobody but the Super Admin
     * touches files uploaded by others.
     *
     * @return void
     */
    public function test_upload_and_manage_files()
    {
        $upload = fn ($role, $name = 'photo.jpg') => $this->asRole($role)->post('/admin/upload_files', ['file' => UploadedFile::fake()->image($name)]);

        // Refused
        $upload('guest')->assertRedirect('/login');
        $upload('customer')->assertStatus(403);
        foreach (['admin', 'viewer'] as $role) {
            $upload($role)->assertJsonPath('status', 'failure')->assertJsonPath('message', 'Unauthorized Access');
        }
        $this->assertSame(1, Upload::count());

        // Upload
        $response = $upload('manager')->assertStatus(200)->assertJsonPath('status', 'success');
        $file = Upload::find($response->json('upload.id'));
        $this->assertSame($this->users['manager']->id, (int) $file->user_id);
        $this->assertFileExists($file->path);
        $this->assertSame(1, LALog::where('type', 'UPLOAD_CREATED')->where('context_id', $file->id)->count());
        $this->asRole('manager')->get('/admin/uploaded_files')->assertStatus(200)->assertJsonFragment(['id' => $file->id, 'name' => 'photo.jpg']);

        // Caption, name, visibility
        $edits = [
            ['/admin/uploads_update_caption', ['file_id' => $file->id, 'caption' => 'A caption']],
            ['/admin/uploads_update_filename', ['file_id' => $file->id, 'filename' => 'renamed.jpg']],
            ['/admin/uploads_update_public', ['file_id' => $file->id, 'public' => 'public']],
        ];
        foreach ($edits as [$url, $data]) {
            $this->asRole('viewer')->post($url, $data)->assertJsonPath('message', 'Unauthorized Access');
            $this->asRole('manager')->post($url, $data)->assertJsonPath('status', 'success');
        }
        $file->refresh();
        $this->assertSame(['A caption', 'renamed.jpg', 1], [$file->caption, $file->name, (int) $file->public]);
        $this->assertFileExists($file->path);
        $this->get('/files/'.$file->hash.'/renamed.jpg')->assertStatus(200);

        // A new name cannot move the file out of the uploads folder
        $this->asRole('manager')->post('/admin/uploads_update_filename', ['file_id' => $file->id, 'filename' => '../../public/moved.jpg'])
            ->assertJsonPath('status', 'success');
        $file->refresh();
        $this->assertSame('moved.jpg', $file->name);
        $this->assertSame(storage_path('uploads'), dirname($file->path));
        $this->assertFileDoesNotExist(public_path('moved.jpg'));
        $this->asRole('manager')->post('/admin/uploads_update_filename', ['file_id' => $file->id, 'filename' => '../'])
            ->assertJsonPath('message', 'Invalid file name');

        // ... nor give it a type that cannot be uploaded (issue #327)
        $this->asRole('manager')->post('/admin/uploads_update_filename', ['file_id' => $file->id, 'filename' => 'moved.php'])
            ->assertJsonPath('message', 'File type not allowed');
        $this->assertSame('moved.jpg', $file->fresh()->name);
        $this->asRole('manager')->post('/admin/uploads_update_filename', ['file_id' => $file->id, 'filename' => 'a"<b>.pdf'])
            ->assertJsonPath('status', 'success');
        $this->assertSame(['a__b_.pdf', 'pdf'], [$file->fresh()->name, $file->fresh()->extension]);

        // Making it private again
        $this->asRole('manager')->post('/admin/uploads_update_public', ['file_id' => $file->id])->assertJsonPath('status', 'success');
        $this->assertSame(0, (int) $file->fresh()->public);

        // Files of others: only the Super Admin
        $seeded = Upload::where('id', '!=', $file->id)->first();
        $this->asRole('manager')->post('/admin/uploads_update_caption', ['file_id' => $seeded->id, 'caption' => 'Hijacked'])
            ->assertJsonPath('status', 'failure');
        $this->asRole('manager')->post('/admin/uploads_delete_file', ['file_id' => $seeded->id])->assertJsonPath('status', 'failure');
        $this->assertNotSame('Hijacked', $seeded->fresh()->caption);
        $this->asRole('super_admin')->post('/admin/uploads_update_caption', ['file_id' => $file->id, 'caption' => 'By SA'])
            ->assertJsonPath('status', 'success');

        // Delete
        $this->asRole('viewer')->post('/admin/uploads_delete_file', ['file_id' => $file->id])->assertJsonPath('message', 'Unauthorized Access');
        $this->asRole('manager')->post('/admin/uploads_delete_file', ['file_id' => $file->id])->assertJsonPath('status', 'success');
        $this->assertNull(Upload::find($file->id));
        $this->assertSame(1, LALog::where('type', 'UPLOAD_DELETED')->where('context_id', $file->id)->count());
    }

    /**
     * Only the types in config('laraadmin.uploads.allowed_extensions') can be uploaded, up to the size limit,
     * and file names cannot carry markup (issue #327).
     *
     * @return void
     */
    public function test_upload_type_size_and_name()
    {
        $upload = fn ($file) => $this->asRole('manager')->post('/admin/upload_files', ['file' => $file, 'public' => 'public']);

        foreach (['evil.php', 'evil.phtml', 'page.html', 'script.js', 'evil.PHP', 'archive.zip'] as $name) {
            $upload(UploadedFile::fake()->createWithContent($name, '<?php echo "x"; ?>'))->assertStatus(422)->assertJsonPath('status', 'error');
        }
        $upload(UploadedFile::fake()->create('big.pdf', 2049, 'application/pdf'))->assertStatus(422);
        $this->assertSame(1, Upload::count());

        $response = $upload(UploadedFile::fake()->image('a"><img src=x onerror=alert(1)>.png'))->assertStatus(200);
        $this->assertSame('a___img src=x onerror=alert(1)_.png', $response->json('upload.name'));

        config(['laraadmin.uploads.allowed_extensions' => ['txt']]);
        $upload(UploadedFile::fake()->createWithContent('notes.txt', 'Hello'))->assertStatus(200);
        $upload(UploadedFile::fake()->image('photo.jpg'))->assertStatus(422);
    }

    /**
     * Only files a browser shows passively are served inline. HTML, SVG, and anything else whose content is not a
     * known safe type (whatever its name) is downloaded, not shown as a page of the site.
     *
     * @return void
     */
    public function test_files_are_served_inline_only_when_safe()
    {
        $files = [
            'image.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            'fake.jpg' => '<html><script>alert(1)</script></html>',
            'source.png' => '<?php echo "x"; ?>',
        ];
        foreach ($files as $name => $content) {
            $response = $this->asRole('super_admin')->post('/admin/upload_files', [
                'file' => UploadedFile::fake()->createWithContent($name, $content), 'public' => 'public',
            ])->assertJsonPath('status', 'success');
            $file = Upload::find($response->json('upload.id'));

            $this->asRole('guest')->get('/files/'.$file->hash.'/'.$name)->assertStatus(200)->assertDownload($name);
        }

        $image = Upload::first();
        $this->get('/files/'.$image->hash.'/'.$image->name)->assertStatus(200)
            ->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * Thumbnails (?s=) are whole numbers of pixels up to config('laraadmin.uploads.thumbnail_max_size'),
     * so a guest cannot make the server allocate huge images or fill the disk with thumbnails (issue #328).
     *
     * @return void
     */
    public function test_thumbnail_size_is_bounded()
    {
        $response = $this->asRole('manager')->post('/admin/upload_files', ['file' => UploadedFile::fake()->image('dot.png', 40, 20), 'public' => 'public']);
        $file = Upload::find($response->json('upload.id'));
        $url = '/files/'.$file->hash.'/dot.png?s=';
        $thumb = fn ($size) => storage_path('thumbnails/'.basename($file->path).'-'.$size.'x'.$size);

        $sizes = ['150' => 150, '20000' => 1000, '99999999999999999999' => 1000, '0' => 1, '-1' => 150, '1e3' => 150, '3000.0' => 150, 'abc' => 150];
        foreach ($sizes as $asked => $made) {
            $this->asRole('guest')->get($url.$asked)->assertStatus(200)->assertHeader('Content-Type', 'image/png');
            $this->assertFileExists($thumb($made), 's='.$asked);
            [$width, $height] = getimagesize($thumb($made));
            $this->assertSame([$made, $made], [$width, $height], 's='.$asked);
        }
        $this->get('/files/'.$file->hash.'/dot.png?s[]=1')->assertStatus(200);
        $this->assertCount(3, glob(storage_path('thumbnails/'.basename($file->path).'-*')));

        // A file GD cannot resize is served as it is
        $response = $this->asRole('manager')->post('/admin/upload_files', [
            'file' => UploadedFile::fake()->create('doc.pdf', 1, 'application/pdf'), 'public' => 'public',
        ]);
        $pdf = Upload::find($response->json('upload.id'));
        $this->get('/files/'.$pdf->hash.'/doc.pdf?s=150')->assertStatus(200);
    }

    /**
     * Refreshing upload paths (after copying a site) needs edit access to Uploads.
     *
     * @return void
     */
    public function test_update_local_upload_paths()
    {
        Upload::query()->update(['path' => '/old/server/storage/uploads/Hello-World-by-Tim-Bogdanov.jpg']);

        $this->asRole('guest')->get('/admin/update_local_upload_paths')->assertRedirect('/login');
        $this->asRole('customer')->get('/admin/update_local_upload_paths')->assertStatus(403);
        foreach (['admin', 'viewer'] as $role) {
            $this->asRole($role)->get('/admin/update_local_upload_paths')->assertRedirect('/admin');
        }
        $this->assertStringStartsWith('/old/server', Upload::first()->path);

        $this->asRole('manager')->get('/admin/update_local_upload_paths')->assertRedirect('/admin/uploads');
        $this->assertSame(storage_path('uploads/Hello-World-by-Tim-Bogdanov.jpg'), Upload::first()->path);
    }
}
