<?php

namespace Tests\Feature\Access;

use App\Helpers\LAFormMaker;
use App\Helpers\LAHtmlSanitizer;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LAModule;
use App\Models\LAModuleFieldType;
use App\Models\Upload;
use Tests\Concerns\ActsAsRoles;
use Tests\TestCase;

/**
 * Markup typed into a record by one user does not run in the browser of another (stored XSS, issues #325 and #326).
 */
class StoredMarkupTest extends TestCase
{
    use ActsAsRoles;

    /** Breaks out of an attribute if not escaped, and runs as a tag if not escaped */
    public const PAYLOAD = '"\'><img src=x onerror=alert(1)>';

    public const IMG = '<img src=x onerror=alert(1)>';

    public const SCRIPT = '<script>alert(document.domain)</script>';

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
    }

    /**
     * @la_display escapes the value of every field type, and cleans HTML fields.
     *
     * @return void
     */
    public function test_display_escapes_every_field_type()
    {
        $this->actingAs($this->users['super_admin']);
        $upload = Upload::create([
            'name' => self::PAYLOAD.'.jpg', 'path' => storage_path('uploads/none.jpg'), 'extension' => 'jpg', 'caption' => '',
            'hash' => 'markuptest0000000000', 'public' => true, 'user_id' => $this->users['super_admin']->id,
        ]);
        $list = json_encode([self::PAYLOAD]);
        $values = [
            'Address' => self::PAYLOAD, 'Currency' => self::PAYLOAD, 'Decimal' => self::PAYLOAD, 'Email' => self::PAYLOAD,
            'Float' => self::PAYLOAD, 'Integer' => self::PAYLOAD, 'Mobile' => self::PAYLOAD, 'Name' => self::PAYLOAD,
            'Radio' => self::PAYLOAD, 'String' => self::PAYLOAD, 'Textarea' => self::PAYLOAD, 'TextField' => self::PAYLOAD,
            'URL' => self::PAYLOAD, 'Location' => self::PAYLOAD, 'Color' => self::PAYLOAD, 'HTML' => self::PAYLOAD,
            'JSON' => self::PAYLOAD, 'Dropdown' => self::PAYLOAD, 'List' => $list, 'Taginput' => $list,
            'Multiselect' => $list, 'Checklist' => json_encode([['title' => self::PAYLOAD, 'checked' => 'false']]),
            'File' => $upload->id, 'Files' => json_encode([(string) $upload->id]),
        ];

        foreach ($values as $type => $value) {
            $module = LAModule::get('Employees');
            $fields = $module->fields;
            $fields['about']['field_type'] = LAModuleFieldType::where('name', $type)->first()->id;
            $fields['about']['label'] = self::PAYLOAD;
            $fields['about']['popup_vals'] = in_array($type, ['Dropdown', 'Multiselect'], true) ? $list : '';
            $module->fields = $fields;
            $module->row = (object) ['id' => 1, 'about' => $value];

            $html = LAFormMaker::display($module, 'about');
            $this->assertStringNotContainsString('<img src=x', $html, $type);
            if ($type === 'HTML') {
                $this->assertStringNotContainsString('onerror', LAFormMaker::display($module, 'about', false));
            }
        }
    }

    /**
     * URL fields link only to safe schemes, and Color fields only accept colours inside the style attribute.
     *
     * @return void
     */
    public function test_display_url_and_color()
    {
        $this->actingAs($this->users['super_admin']);
        $show = function ($type, $value) {
            $module = LAModule::get('Employees');
            $fields = $module->fields;
            $fields['about']['field_type'] = LAModuleFieldType::where('name', $type)->first()->id;
            $module->fields = $fields;
            $module->row = (object) ['id' => 1, 'about' => $value];

            return LAFormMaker::display($module, 'about', false);
        };

        foreach (['javascript:alert(1)', ' JaVa'."\t".'script:alert(1)', 'data:text/html,<b>x</b>', 'vbscript:x'] as $url) {
            $this->assertStringNotContainsString('href', $show('URL', $url), $url);
        }
        foreach (['https://laraadmin.com', 'http://example.com/a?b=c', 'example.com', 'mailto:a@example.com'] as $url) {
            $this->assertStringContainsString('href="'.e($url).'"', $show('URL', $url), $url);
        }

        $this->assertStringContainsString('background-color:#ff0000;', $show('Color', '#ff0000'));
        $this->assertStringContainsString('background-color:rgb(1, 2, 3);', $show('Color', 'rgb(1, 2, 3)'));
        $this->assertStringNotContainsString('style', $show('Color', 'red;position:fixed;top:0'));
        $this->assertStringNotContainsString('style', $show('Color', "red' onmouseover='alert(1)"));
    }

    /**
     * The HTML sanitizer keeps editor formatting and removes active content.
     *
     * @return void
     */
    public function test_html_sanitizer()
    {
        $kept = [
            '<p style="text-align: center;">a</p>',
            '<a href="https://laraadmin.com" target="_blank">a</a>',
            '<a href="/blog/x">a</a>',
            '<img src="/files/abc/pic.png" style="width: 50%;" alt="a" />',
            '<table class="table table-bordered"><tbody><tr><td>c</td></tr></tbody></table>',
            '<iframe src="https://www.youtube.com/embed/abc" width="640" height="360"></iframe>',
        ];
        foreach ($kept as $html) {
            $this->assertSame($html, LAHtmlSanitizer::clean($html));
        }

        $removed = [
            self::SCRIPT => '',
            self::IMG => '<img src="x" />',
            '<a href="javascript:alert(1)">a</a>' => '<a>a</a>',
            '<svg onload=alert(1)></svg>' => '',
            '<iframe src="https://evil.example.com/"></iframe>' => '<iframe></iframe>',
            '<p style="color: red; background: url(javascript:alert(1)); position: fixed">a</p>' => '<p style="color: red;">a</p>',
            '<a href="/x" target="x" onclick="alert(1)">a</a>' => '<a href="/x" target="_blank">a</a>',
        ];
        foreach ($removed as $html => $clean) {
            $this->assertSame($clean, LAHtmlSanitizer::clean($html), $html);
        }
    }

    /**
     * Issue #325: a blog post's content is cleaned when saved and when shown, on the public site and in the admin panel.
     *
     * @return void
     */
    public function test_blog_post_content_is_sanitized()
    {
        $ajax = ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $this->asRole('manager')->post('/admin/blog_posts', [
            'title' => 'Markup post', 'url' => 'markup-post', 'status' => 'Published', 'author_id' => 1,
            'post_date' => '01/01/2024', 'excerpt' => 'x', 'content' => '<p>Hello</p>'.self::SCRIPT.self::IMG,
        ], $ajax)->assertStatus(201);
        $post = BlogPost::where('url', 'markup-post')->firstOrFail();
        $this->assertSame('<p>Hello</p><img src="x" />', $post->content);

        // Saved before content was cleaned on save
        $post->forceFill(['content' => '<p>Old</p>'.self::SCRIPT])->save();
        $pages = [
            ['guest', '/blog/markup-post'],
            ['super_admin', '/admin/blog_posts/'.$post->id],
            ['super_admin', '/admin/blog_posts/'.$post->id.'/edit'],
        ];
        foreach ($pages as [$role, $url]) {
            $html = $this->asRole($role)->get($url)->assertStatus(200)->getContent();
            $this->assertStringNotContainsString(self::SCRIPT, $html, $url);
            $this->assertStringContainsString('Old', $html, $url);
        }
    }

    /**
     * Issue #326: an employee name typed by a lower role is escaped on the Super Admin's pages,
     * and so is a related record shown in a listing.
     *
     * @return void
     */
    public function test_module_record_values_are_escaped()
    {
        $ajax = ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $department = Department::first();
        $department->forceFill(['name' => self::IMG])->save();

        $this->asRole('manager')->post('/admin/employees', [
            'name' => self::SCRIPT, 'designation' => 'Tester', 'gender' => 'Male', 'phone_primary' => '1234567890',
            'email_primary' => 'markup@example.com', 'city' => 'Pune', 'address' => 'Some address', 'dept' => $department->id,
            'role' => 3, 'date_birth' => '01/01/1990', 'date_hire' => '01/01/2020',
        ], $ajax)->assertStatus(201);
        $employee = Employee::where('email_primary', 'markup@example.com')->firstOrFail();
        $this->assertSame(self::SCRIPT, $employee->name);

        // The employee's page shows its name and its department's name
        $html = $this->asRole('super_admin')->get('/admin/employees/'.$employee->id)->assertStatus(200)->getContent();
        $this->assertStringNotContainsString(self::SCRIPT, $html);
        $this->assertStringContainsString(e(self::SCRIPT), $html);
        $this->assertStringNotContainsString('<img src=x', $html);

        // Listing cells are HTML. Related records (category, author) are looked up apart from the DataTables query.
        $category = new BlogCategory;
        $category->forceFill(['name' => self::IMG, 'url' => 'markup', 'description' => ''])->save();
        BlogPost::first()->forceFill(['category_id' => $category->id, 'author_id' => $employee->id])->save();
        $listings = ['/admin/employee_dt_ajax', '/admin/blog_post_dt_ajax'];
        foreach ($listings as $url) {
            $rows = $this->asRole('super_admin')->get($url.'?draw=1&start=0&length=50')->assertStatus(200)->json('data');
            $cells = json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString(e(self::SCRIPT), $cells, $url);
            $this->assertStringNotContainsString('<script>', $cells, $url);
            $this->assertStringNotContainsString('<img src=x', $cells, $url);
        }
        $this->assertStringContainsString(e(self::IMG), $cells);
    }

    /**
     * Listing cells are escaped exactly once: DataTables escapes plain columns, and related records are
     * escaped when they are looked up. Escaping twice would show "&amp;" and "&lt;b&gt;" as text.
     *
     * @return void
     */
    public function test_listing_cells_are_escaped_once()
    {
        $name = 'Tom & Jerry\'s "<b>x</b>"';
        $once = e($name);
        $this->assertNotSame(e($once), $once);
        $link = fn ($path, $id) => '<a '.config('laraadmin.ajaxload').' href="'.url('admin/'.$path.'/'.$id).'">'.$once.'</a>';
        $row = function ($url, $id) {
            $rows = $this->asRole('super_admin')->get($url.'?draw=1&start=0&length=50')->assertStatus(200)->json('data');
            foreach ($rows as $row) {
                if ((int) $row['id'] === $id) {
                    return $row;
                }
            }
            $this->fail("Row $id is missing from $url");
        };

        $employee = Employee::where('email_primary', 'manager@example.com')->firstOrFail();
        $employee->forceFill(['name' => $name, 'designation' => $name])->save();
        $category = new BlogCategory;
        $category->forceFill(['name' => $name, 'url' => 'escaped-once', 'description' => $name])->save();
        $post = BlogPost::first();
        $post->forceFill(['title' => $name, 'category_id' => $category->id, 'author_id' => $employee->id])->save();

        $cells = $row('/admin/employee_dt_ajax', $employee->id);
        $this->assertSame($link('employees', $employee->id), $cells['name']);
        $this->assertSame($once, $cells['designation']);

        $cells = $row('/admin/blog_category_dt_ajax', $category->id);
        $this->assertSame($link('blog_categories', $category->id), $cells['name']);
        $this->assertSame($once, $cells['description']);

        $cells = $row('/admin/blog_post_dt_ajax', $post->id);
        $this->assertSame($link('blog_posts', $post->id), $cells['title']);
        $this->assertSame($link('blog_categories', $category->id), $cells['category_id']);
        $this->assertSame($link('employees', $employee->id), $cells['author_id']);
    }
}
