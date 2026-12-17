<?php

/***
 * Controller generated using LaraAdmin
 * Help: https://laraadmin.com
 * LaraAdmin is open-sourced software licensed under the MIT license.
 * Developed by: Dwij IT Solutions
 * Developer Website: https://dwijitsolutions.com
 */

namespace App\Http\Controllers\LA;

use App\Helpers\LAHelper;
use App\Http\Controllers\Controller;
use App\Models\LALog;
use App\Models\LAModule;
use App\Models\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Response as FacadeResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laraadmin\Entrust\EntrustFacade as Entrust;

class UploadsController extends Controller
{
    public $show_action = true;

    public function __construct()
    {
        // for authentication (optional)
        $this->middleware('auth', ['except' => 'get_file']);
    }

    /**
     * Display a listing of the Uploads.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $module = LAModule::get('Uploads');

        if (LAModule::hasAccess($module->id)) {
            return View('la.uploads.index', [
                'show_actions' => $this->show_action,
                'module' => $module
            ]);
        } else {
            return redirect(config('laraadmin.adminRoute').'/');
        }
    }

    /**
     * Get file.
     *
     * @return \Illuminate\Http\Response
     */
    public function get_file(Request $request, $hash, $name)
    {
        $upload = Upload::where('hash', $hash)->first();

        // Validate Upload Hash & Filename
        if (! isset($upload->id) || $upload->name != $name) {
            abort(404);
        }

        if ($upload->public == 1) {
            $upload->public = true;
        } else {
            $upload->public = false;
        }

        // Validate if Image is Public
        if (! $upload->public && ! isset(Auth::user()->id)) {
            abort(403);
        }

        if ($upload->public || Entrust::hasRole('SUPER_ADMIN') || Auth::user()->id == $upload->user_id) {
            $path = $upload->path;

            if (! File::exists($path)) {
                abort(404);
            }

            // Check if thumbnail
            $size = $request->input('s');
            if (isset($size)) {
                $size = self::thumbnailSize($size);
                $thumbpath = storage_path('thumbnails/'.basename($upload->path).'-'.$size.'x'.$size);

                if (File::exists($thumbpath)) {
                    $path = $thumbpath;
                } elseif (LAHelper::createThumbnail($upload->path, $thumbpath, $size, $size, 'transparent')) {
                    $path = $thumbpath;
                }
                // Otherwise GD cannot resize this file (not a GIF, JPEG or PNG): serve the original
            }

            $file = File::get($path);
            $type = File::mimeType($path);

            // Only types a browser shows passively are served inline. Everything else, including files a browser
            // would run as a page (HTML, SVG, XML) or show as source (PHP), is downloaded.
            $download = $request->input('download');
            if (isset($download) || ! self::isInlineType($type)) {
                return response()->download($path, $upload->name);
            } else {
                $response = FacadeResponse::make($file, 200);
                $response->header('Content-Type', $type);
                $response->header('X-Content-Type-Options', 'nosniff');
            }

            return $response;
        } else {
            abort(403);
        }
    }

    /**
     * Upload fiels via DropZone.js.
     *
     * @return \Illuminate\Http\Response
     */
    public function upload_files(Request $request)
    {
        if (LAModule::hasAccess('Uploads', 'create')) {
            if ($request->hasFile('file')) {
                $validation = Validator::make($request->all(), [
                    'file' => [
                        'file',
                        'max:'.(int) config('laraadmin.uploads.max_size', 2048),
                        'extensions:'.implode(',', self::allowedExtensions()),
                    ],
                ]);
                if ($validation->fails()) {
                    // Dropzone shows the "error" key
                    return response()->json([
                        'status' => 'error',
                        'error' => $validation->errors()->first('file'),
                    ], 422);
                }
                $file = $request->file('file');

                $folder = storage_path('uploads');
                $filename = self::safeFilename($file->getClientOriginalName());
                if ($filename === '' || $filename === '.' || $filename === '..') {
                    return response()->json([
                        'status' => 'error',
                        'error' => 'Invalid file name',
                    ], 422);
                }

                $date_append = date('Y-m-d-His-');
                $upload_success = $request->file('file')->move($folder, $date_append.$filename);

                if ($upload_success) {
                    // Get public preferences
                    // config("laraadmin.uploads.default_public")
                    $public = $request->input('public');
                    if (isset($public)) {
                        $public = true;
                    } else {
                        $public = false;
                    }

                    $upload = Upload::create([
                        'name' => $filename,
                        'path' => $folder.DIRECTORY_SEPARATOR.$date_append.$filename,
                        'extension' => pathinfo($filename, PATHINFO_EXTENSION),
                        'caption' => '',
                        'hash' => '',
                        'public' => $public,
                        'user_id' => Auth::user()->id
                    ]);
                    // apply unique random hash to file
                    while (true) {
                        $hash = strtolower(Str::random(20));
                        if (! Upload::where('hash', $hash)->count()) {
                            $upload->hash = $hash;
                            break;
                        }
                    }
                    $upload->save();

                    // Add LALog
                    LALog::make('Uploads.UPLOAD_CREATED', [
                        'title' => 'Upload Created',
                        'module_id' => 'Uploads',
                        'context_id' => $upload->id,
                        'content' => $upload,
                        'user_id' => Auth::user()->id,
                        'notify_to' => '[]'
                    ]);

                    return response()->json([
                        'status' => 'success',
                        'upload' => $upload
                    ], 200);
                } else {
                    return response()->json([
                        'status' => 'error'
                    ], 400);
                }
            } else {
                return response()->json('error: upload file not found.', 400);
            }
        } else {
            return response()->json([
                'status' => 'failure',
                'message' => 'Unauthorized Access'
            ]);
        }
    }

    /**
     * Get all files from uploads folder.
     *
     * @return \Illuminate\Http\Response
     */
    public function uploaded_files()
    {
        if (LAModule::hasAccess('Uploads', 'view')) {
            $uploads = [];

            // print_r(Auth::user()->roles);
            if (Entrust::hasRole('SUPER_ADMIN')) {
                $uploads = Upload::orderBy('updated_at', 'desc')->get();
            } else {
                if (config('laraadmin.uploads.private_uploads')) {
                    // Upload::where('user_id', 0)->first();
                    $uploads = Auth::user()->uploads;
                } else {
                    $uploads = Upload::all();
                }
            }
            $uploads2 = [];
            foreach ($uploads as $upload) {
                $u = (object) [];
                $u->id = $upload->id;
                $u->name = $upload->name;
                $u->extension = $upload->extension;
                $u->hash = $upload->hash;
                $u->public = $upload->public;
                $u->caption = $upload->caption;
                if (isset($upload->user->id)) {
                    $u->user = $upload->user->name;
                }

                $uploads2[] = $u;
            }

            // $folder = storage_path('/uploads');
            // $files = array();
            // if(file_exists($folder)) {
            //     $filesArr = File::allFiles($folder);
            //     foreach ($filesArr as $file) {
            //         $files[] = $file->getfilename();
            //     }
            // }
            // return response()->json(['files' => $files]);
            return response()->json(['uploads' => $uploads2]);
        } else {
            return response()->json([
                'status' => 'failure',
                'message' => 'Unauthorized Access'
            ]);
        }
    }

    /**
     * Update Uploads Caption.
     *
     * @return \Illuminate\Http\Response
     */
    public function update_caption(Request $request)
    {
        if (LAModule::hasAccess('Uploads', 'edit')) {
            $file_id = $request->input('file_id');
            $caption = $request->input('caption');

            $upload_old = Upload::find($file_id);
            $upload = Upload::find($file_id);
            if (isset($upload->id)) {
                if ($upload->user_id == Auth::user()->id || Entrust::hasRole('SUPER_ADMIN')) {
                    // Update Caption
                    $upload->caption = $caption;
                    $upload->save();

                    // Add LALog
                    LALog::make('Uploads.UPLOAD_UPDATED', [
                        'title' => 'Upload Caption Updated',
                        'module_id' => 'Uploads',
                        'context_id' => $upload->id,
                        'content' => [
                            'old' => $upload_old,
                            'new' => $upload
                        ],
                        'user_id' => Auth::user()->id,
                        'notify_to' => '[]'
                    ]);

                    return response()->json([
                        'status' => 'success'
                    ]);
                } else {
                    return response()->json([
                        'status' => 'failure',
                        'message' => 'Upload not found'
                    ]);
                }
            } else {
                return response()->json([
                    'status' => 'failure',
                    'message' => 'Upload not found'
                ]);
            }
        } else {
            return response()->json([
                'status' => 'failure',
                'message' => 'Unauthorized Access'
            ]);
        }
    }

    /**
     * Update Uploads Filename.
     *
     * @return \Illuminate\Http\Response
     */
    public function update_filename(Request $request)
    {
        if (LAModule::hasAccess('Uploads', 'edit')) {
            $file_id = $request->input('file_id');
            // A plain file name: the file must stay in the uploads folder
            $filename = self::safeFilename($request->input('filename'));
            if ($filename === '' || $filename === '.' || $filename === '..') {
                return response()->json([
                    'status' => 'failure',
                    'message' => 'Invalid file name'
                ]);
            }

            $upload_old = Upload::find($file_id);
            $upload = Upload::find($file_id);

            $folder = storage_path('uploads');
            $date_append = date('Y-m-d-His-');
            if (isset($upload->id)) {
                if ($upload->user_id == Auth::user()->id || Entrust::hasRole('SUPER_ADMIN')) {
                    // The new name may keep the file's extension, or use one that can be uploaded
                    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                    if ($extension !== strtolower((string) $upload_old->extension) && ! in_array($extension, self::allowedExtensions(), true)) {
                        return response()->json([
                            'status' => 'failure',
                            'message' => 'File type not allowed'
                        ]);
                    }

                    $basename = basename($upload_old->path, $upload_old->extension);
                    rename($folder.DIRECTORY_SEPARATOR.$basename.$upload_old->extension, $folder.DIRECTORY_SEPARATOR.$date_append.$filename);

                    // Update filename
                    $upload->name = $filename;
                    $upload->extension = pathinfo($filename, PATHINFO_EXTENSION);
                    $upload->path = $folder.DIRECTORY_SEPARATOR.$date_append.$filename;
                    $upload->save();

                    // Add LALog
                    LALog::make('Uploads.UPLOAD_UPDATED', [
                        'title' => 'Upload filename Updated',
                        'module_id' => 'Uploads',
                        'context_id' => $upload->id,
                        'content' => [
                            'old' => $upload_old,
                            'new' => $upload
                        ],
                        'user_id' => Auth::user()->id,
                        'notify_to' => '[]'
                    ]);

                    return response()->json([
                        'status' => 'success'
                    ]);
                } else {
                    return response()->json([
                        'status' => 'failure',
                        'message' => 'Unauthorized Access 1'
                    ]);
                }
            } else {
                return response()->json([
                    'status' => 'failure',
                    'message' => 'Upload not found'
                ]);
            }
        } else {
            return response()->json([
                'status' => 'failure',
                'message' => 'Unauthorized Access'
            ]);
        }
    }

    /**
     * Update Uploads Public Visibility.
     *
     * @return \Illuminate\Http\Response
     */
    public function update_public(Request $request)
    {
        if (LAModule::hasAccess('Uploads', 'edit')) {
            $file_id = $request->input('file_id');
            $public = $request->input('public');
            if (isset($public)) {
                $public = true;
            } else {
                $public = false;
            }

            $upload_old = Upload::find($file_id);
            $upload = Upload::find($file_id);
            if (isset($upload->id)) {
                if ($upload->user_id == Auth::user()->id || Entrust::hasRole('SUPER_ADMIN')) {
                    // Update Caption
                    $upload->public = $public;
                    $upload->save();

                    // Add LALog
                    if ($public != $upload_old->public) {
                        LALog::make('Uploads.UPLOAD_UPDATED', [
                            'title' => 'Upload is_public Updated',
                            'module_id' => 'Uploads',
                            'context_id' => $upload->id,
                            'content' => [
                                'old' => $upload_old,
                                'new' => $upload
                            ],
                            'user_id' => Auth::user()->id,
                            'notify_to' => '[]'
                        ]);
                    }

                    return response()->json([
                        'status' => 'success'
                    ]);
                } else {
                    return response()->json([
                        'status' => 'failure',
                        'message' => 'Unauthorized Access 1'
                    ]);
                }
            } else {
                return response()->json([
                    'status' => 'failure',
                    'message' => 'Upload not found'
                ]);
            }
        } else {
            return response()->json([
                'status' => 'failure',
                'message' => 'Unauthorized Access'
            ]);
        }
    }

    /**
     * Remove the specified upload from storage.
     *
     * @return \Illuminate\Http\Response
     */
    public function delete_file(Request $request)
    {
        if (LAModule::hasAccess('Uploads', 'delete')) {
            $file_id = $request->input('file_id');

            $upload = Upload::find($file_id);
            if (isset($upload->id)) {
                if ($upload->user_id == Auth::user()->id || Entrust::hasRole('SUPER_ADMIN')) {
                    // Update Caption
                    $upload->delete();

                    // Add LALog
                    LALog::make('Uploads.UPLOAD_DELETED', [
                        'title' => 'Upload Deleted',
                        'module_id' => 'Uploads',
                        'context_id' => $upload->id,
                        'content' => $upload,
                        'user_id' => Auth::user()->id,
                        'notify_to' => '[]'
                    ]);

                    return response()->json([
                        'status' => 'success'
                    ]);
                } else {
                    return response()->json([
                        'status' => 'failure',
                        'message' => 'Unauthorized Access 1'
                    ]);
                }
            } else {
                return response()->json([
                    'status' => 'failure',
                    'message' => 'Upload not found'
                ]);
            }
        } else {
            return response()->json([
                'status' => 'failure',
                'message' => 'Unauthorized Access'
            ]);
        }
    }

    public function update_local_upload_paths()
    {
        if (! LAModule::hasAccess('Uploads', 'edit')) {
            return redirect(config('laraadmin.adminRoute').'/');
        }

        Upload::update_local_upload_paths();

        return redirect(config('laraadmin.adminRoute').'/uploads');
    }

    /**
     * File extensions that can be uploaded, or a file renamed to, in lower case.
     *
     * @return array<int, string>
     */
    private static function allowedExtensions()
    {
        $extensions = config('laraadmin.uploads.allowed_extensions', ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'pdf']);

        return array_values(array_map(fn ($extension) => strtolower(trim($extension)), $extensions));
    }

    /**
     * A file name without folders, safe to put in a URL path and in HTML.
     * Characters that could start a tag, end an attribute or the URL path (< > " ' & ? # % and others) become "_".
     *
     * @param  mixed  $name
     * @return string
     */
    private static function safeFilename($name)
    {
        $name = trim(basename(str_replace('\\', '/', (string) $name)));

        return trim((string) preg_replace('/[^\p{L}\p{M}\p{N} ._\-()\[\]+,=@]/u', '_', $name));
    }

    /**
     * The thumbnail size asked for with ?s=, as a whole number of pixels between 1 and
     * config('laraadmin.uploads.thumbnail_max_size'). Anything that is not a whole number gives 150, as before.
     * A fixed range also limits how many thumbnails one image can have on disk.
     *
     * @param  mixed  $size
     * @return int
     */
    private static function thumbnailSize($size)
    {
        if (! is_string($size) || ! ctype_digit($size)) {
            return 150;
        }

        return max(1, min((int) $size, (int) config('laraadmin.uploads.thumbnail_max_size', 1000)));
    }

    /**
     * Whether a file of this MIME type is shown in the browser instead of downloaded.
     *
     * @param  string|false  $type
     * @return bool
     */
    private static function isInlineType($type)
    {
        $inline = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp', 'application/pdf', 'text/plain'];

        return in_array($type, $inline, true) || str_starts_with((string) $type, 'audio/') || str_starts_with((string) $type, 'video/');
    }
}
