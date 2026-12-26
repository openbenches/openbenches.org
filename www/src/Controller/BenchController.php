<?php
namespace App\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Annotation\Route;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\AcceptHeader;

use App\Service\BenchFunctions;
use App\Service\SearchFunctions;

class BenchController extends AbstractController
{
	#[Route('/bench/random/', name: 'random_bench')]
	public function random_bench(): Response {
		$benchFunctions = new BenchFunctions();
		$benchID = $benchFunctions->getRandomBenchID();
		return $this->redirect("/bench/{$benchID}");
	}

	#[Route('/bench/{bench_id}', name: 'show_bench')]
	public function show_bench($bench_id): Response {

		//	Bench IDs are always numbers.
		if (!is_numeric( $bench_id )) {
			//	Generate an HTTP 404 response
			throw $this->createNotFoundException( "The bench ID must be an integer. You sent " .
				htmlspecialchars( $bench_id) );
        }
		$benchId = (int) $bench_id;

		$benchFunctions = new BenchFunctions();
		$bench = $benchFunctions->getBench( $bench_id );

		//	Is this a request for HTML or something else?
		$request = Request::createFromGlobals();
		$acceptHeader = AcceptHeader::fromString($request->headers->get('Accept'));

		//	ActivityPub request.
		if ( $acceptHeader->has("application/activity+json") || $acceptHeader->has("application/ld+json") ) {
			//	Convert the timestamp
			$timestamp = date(DATE_RFC3339, strtotime( $bench["timestamp"] ));

			//	Construct the ActivityPub Note
			//	`contentMap` is used to prevent unnecessary "translate this post" pop ups
			$note = [
				"@context"     => array(
					"https://www.w3.org/ns/activitystreams"
				),
				"id"           => "https://openbenches.org/bench/{$benchId}",
				"type"         => "Note",
				"published"    => $timestamp,
				"attributedTo" => "https://bot.openbenches.org/openbenches",
				"inReplyTo"    => null,
				"content"      => $bench["inscription"],
				"contentMap"   => ["en" => $bench["inscription"]],
				"to"           => ["https://www.w3.org/ns/activitystreams#Public"],
				"cc"           => ["https://bot.openbenches.org/followers"],
				"tag"          => null,
				"attachment"   => null
			];

			//	Display the content and terminate
			header("Content-Type: application/activity+json; charset=utf-8");
			echo json_encode( $note );
			die();
		}

		//	Get the comments.
		$comments = $benchFunctions->getCommentsHTML( $bench_id );

		//	Pass everything to Twig.
		if ( isset($bench["bench_id"]) ) {

			//	Set up a response.
			$response = new Response();

			//	Set the eTag based on the contents of the bench array.
			//	https://stackoverflow.com/questions/2254220/php-best-way-to-md5-multi-dimensional-array
			$response->setETag( md5( json_encode( $bench ) ) );

			//	Incoming request.
			$request = Request::createFromGlobals();

			//	If this is a request for content which hasn't changed (based on eTag).
			if ( $response->isNotModified( $request ) ) {
				//	Return a 304 Response.
				return $response;
			}

			//	Render the page.
			$response = $this->render("bench.html.twig", [
				"bench_id"    => $bench["bench_id"],
				"inscription" => $bench["inscription"],
				"longitude"   => $bench["longitude"],
				"latitude"    => $bench["latitude"],
				"addresses"   => $bench["addresses"],
				"medias"      => $bench["medias"],
				"tags"        => $bench["tags"],
				"osmID"       => $bench["osmID"],
				"comments"    => $comments,
			]);

			//	Set up cache.
			//	https://symfony2-document.readthedocs.io/en/latest/book/http_cache.html#more-response-methods
			$response->setCache([
				"etag"     => md5( json_encode( $bench ) ),
				//	30 days.
				"max_age"  => 30*24*60*60,
				"s_maxage" => 30*24*60*60,
				"public"   => true,
			]);

			return $response;
		}

		//	Has it been merged?
		$searchFunctions = new SearchFunctions();
		$mergedBenchID = $searchFunctions->getMergedBench( $bench_id );

		if ( null != $mergedBenchID ) {
			return $this->redirect( "/bench/{$mergedBenchID}" );
		}
		else {
			//	Generate an HTTP 404 response
			throw $this->createNotFoundException( "The bench does not exist." );
		}
	}
}