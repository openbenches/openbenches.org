<?php
namespace App\Controller;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

use App\Service\BenchFunctions;
use App\Service\MediaFunctions;

class ImageController extends AbstractController
{
											// Old oEmbed sizing
	#[Route(["/image/{sha1}", "/media/{sha1}", "/image/{sha1}/{size}"], name: 'show_media')]
	public function show_media( string $sha1 ): BinaryFileResponse {

		//	Forbid direct access to the images.
		//	Hope this reduces the bandwidth eaten up by bots.
		if (empty($_SERVER["HTTP_REFERER"])) {
			throw new HttpException( 402, "Bot requests must send payment." );
		}

		//	Files are stored according to their hash
		//	So "abc123" is stored as "/a/b/abc123.jpg"
		$directory = substr( $sha1, 0, 1);
		$subdirectory = substr( $sha1, 1, 1);
		$photo_path = "photos/" . $directory . "/" . $subdirectory . "/";

		//	Sometimes, broken clients send `/media/abc123.jpg`
		//	This makes sure any errant file extension is stripped off.
		$sha1  = explode( ".", $sha1 )[0];

		$photo_full_path = $photo_path . $sha1 . ".jpg";
		try {
			$response = new BinaryFileResponse( $photo_full_path );
			return $response;
		} catch (\Exception $e) {
			//	Generate an HTTP 404 response
			throw $this->createNotFoundException( "The image does not exist" );
		}
	}

	//	Returns an OGP thumbnail for a specific bench.
	#[Route(["/ogp/{benchID}"], name: "get_ogp")]
	public function get_ogp( int $benchID ): Response {

		//	Get the bench.
		$benchFunctions = new BenchFunctions();
		$bench = $benchFunctions->getBench( $benchID );

		//	If the bench ID is invalid, return an error.
		if ( is_null( $bench["medias"] ) ) {
			//	Generate an HTTP 404 response
			throw $this->createNotFoundException( "The image does not exist" );
		}

		//	Get the first image.
		$media_id = array_key_first( $bench["medias"] );

		//	Get its sha1.
		$sha1 = $bench["medias"][$media_id]["sha1"];

		$cache = new FilesystemAdapter($_ENV["CACHE"] . "cache_ogp");
		$cacheKey = $sha1;

		$jpegBinary = $cache->get( $cacheKey, function (ItemInterface $item) use( $sha1 ): string {
			$item->expiresAfter( 3600000 );
		
			//	Files are stored according to their hash
			//	So "abc123" is stored as "/a/b/abc123.jpg"
			$directory = substr( $sha1, 0, 1);
			$subdirectory = substr( $sha1, 1, 1);
			$photo_path = "photos/" . $directory . "/" . $subdirectory . "/";

			//	Sometimes, broken clients send `/media/abc123.jpg`
			//	This makes sure any errant file extension is stripped off.
			$sha1  = explode( ".", $sha1 )[0];

			$photo_full_path = $photo_path . $sha1 . ".jpg";

			//	Load the image.
			$image = imagecreatefromjpeg( $photo_full_path );

			//	Is this rotated?
			$exif_data = exif_read_data( $photo_full_path );
			$exif_orientation = $exif_data["Orientation"];

			//	Rotate if necessary.
			switch ( $exif_orientation ) {
				case 3:
					$image = imagerotate( $image, 180, 0 );
					break;
				case 6:
					$image = imagerotate( $image, -90, 0 );
					break;
				case 8:
					$image = imagerotate( $image,  90, 0 );
					break;
				default:
					$rotate = 0;
			}

			$image = imagescale( $image, 800 );
		
			//	Generate the JPG with default quality.
			ob_start();
			imagejpeg( $image, null, -1 );
			$jpegBinary = ob_get_clean();
		
			//	Clean up.
			imagedestroy( $image );
			
			//	Return the image.
			return $jpegBinary;
		});
		
		//	Set up a response.
		$response = new Response();
		
		//	Set the eTag based on the hash of this image.
		//	https://stackoverflow.com/questions/2254220/php-best-way-to-md5-multi-dimensional-array
		$response->setETag( md5( $jpegBinary ) );

		//	Incoming request.
		$request = Request::createFromGlobals();

		//	If this is a request for content which hasn't changed (based on eTag).
		if ( $response->isNotModified( $request ) ) {
			//	Return a 304 Response.
			return $response;
		}
		
		//	Send to browser with correct MIME.
		$response = new Response( $jpegBinary, 200, [
			"Content-Type" => "image/jpeg",
		]);

		//	https://symfony2-document.readthedocs.io/en/latest/book/http_cache.html#more-response-methods
		$response->setCache([
			"etag"     => md5( $jpegBinary ),
			//	30 days.
			"max_age"  => 30*24*60*60,
			"s_maxage" => 30*24*60*60,
			"public"   => true,
		]);
		return $response;
	}

	//	Returns a thumbnail for a specific bench.
	#[Route(["/thumb/{benchID}"], name: "get_thumb")]
	public function get_thumb( int $benchID ): Response {

		//	Get the bench.
		$benchFunctions = new BenchFunctions();
		$bench = $benchFunctions->getBench( $benchID );

		//	If the bench ID is invalid, return an error.
		if ( is_null( $bench["medias"] ) ) {
			//	Generate an HTTP 404 response
			throw $this->createNotFoundException( "The image does not exist" );
		}

		//	Get the first image.
		$media_id = array_key_first( $bench["medias"] );

		//	Get its sha1.
		$sha1 = $bench["medias"][$media_id]["sha1"];

		//	Redirect but keep the same URl.
		return $this->forward("App\Controller\ImageController::avif_media", [
			"sha1" => $sha1,
			"size" => 600,
		]);
	}

	#[Route(["/avif/{sha1}", "/avif/{sha1}/{size}"], name: "avif_media")]
	public function avif_media( string $sha1, int $size = 0 ): Response {

		if ( $size > 4096 ) {
			$size = 4096;
		}

		$cache = new FilesystemAdapter($_ENV["CACHE"] . "cache_avif");
		$cacheKey = $sha1 . $size;

		$avifBinary = $cache->get( $cacheKey, function (ItemInterface $item) use( $sha1, $size ): string {
			$item->expiresAfter( 3600000 );
		
			//	Files are stored according to their hash
			//	So "abc123" is stored as "/a/b/abc123.jpg"
			$directory = substr( $sha1, 0, 1);
			$subdirectory = substr( $sha1, 1, 1);
			$photo_path = "photos/" . $directory . "/" . $subdirectory . "/";

			//	Sometimes, broken clients send `/media/abc123.jpg`
			//	This makes sure any errant file extension is stripped off.
			$sha1  = explode( ".", $sha1 )[0];

			$photo_full_path = $photo_path . $sha1 . ".jpg";

			//	Load the image.
			$image = imagecreatefromjpeg( $photo_full_path );

			//	Is this rotated?
			$exif_data = exif_read_data( $photo_full_path );
			$exif_orientation = $exif_data["Orientation"];

			//	Rotate if necessary.
			switch ( $exif_orientation ) {
				case 3:
					$image = imagerotate( $image, 180, 0 );
					break;
				case 6:
					$image = imagerotate( $image, -90, 0 );
					break;
				case 8:
					$image = imagerotate( $image,  90, 0 );
					break;
				default:
					$rotate = 0;
			}

			//	To resize or not to resize?
			if ( $size > 0 ) {
				$image = imagescale( $image, $size );
			}
		
			//	Generate the AVIF with default quality.
			ob_start();
			//	Faster speed to prevent hanging.
			imageavif( image: $image, file: null, quality: -1, speed: 10 );
			$avifBinary = ob_get_clean();
		
			//	Clean up.
			imagedestroy( $image );
			
			//	Return the image.
			return $avifBinary;
		});

		//	Set up a response.
		$response = new Response();

		//	Set the eTag based on the hash of this image.
		//	https://stackoverflow.com/questions/2254220/php-best-way-to-md5-multi-dimensional-array
		$response->setETag( md5( $avifBinary ) );

		//	Incoming request.
		$request = Request::createFromGlobals();

		//	If this is a request for content which hasn't changed (based on eTag).
		if ( $response->isNotModified( $request ) ) {
			//	Return a 304 Response.
			return $response;
		}

		//	Send to browser with correct MIME.
		$response = new Response( $avifBinary, 200, [
			"Content-Type" => "image/avif",
		]);

		//	https://symfony2-document.readthedocs.io/en/latest/book/http_cache.html#more-response-methods
		$response->setCache([
			"etag"     => md5( $avifBinary ),
			//	30 days.
			"max_age"  => 30*24*60*60,
			"s_maxage" => 30*24*60*60,
			"public"   => true,
		]);
		return $response;
	}
}