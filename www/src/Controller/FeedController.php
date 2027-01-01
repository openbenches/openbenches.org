<?php
namespace App\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Annotation\Route;

use Symfony\Component\HttpFoundation\Request;

use App\Service\SearchFunctions;

class FeedController extends AbstractController
{
	#[Route(["/atom.xml", "/atom", "/feed", "/rss"], name: "feed_page")]
	public function feed_page(Request $request): Response {
		
		$searchFunctions = new searchFunctions();

		//	Get the benches associated with this query
		$benches_array = $searchFunctions->getLatestBenches();
		
		if ( $request->getRequestUri() == "/feed" || $request->getRequestUri() == "/rss" ) {
			$feed = "rss";
			$type = "application/rss+xml";	
		} else {
			$feed = "atom";
			$type = "application/atom+xml";	
		}

		//	Render the page
		$contents = $this->renderView("{$feed}.xml.twig", [
			"url"     => "https://openbenches.org/",
			"title"   => "OpenBenches",
			"benches" => $benches_array,
		]);

		//	Create response with correct content type
		$response = new Response();
		$response->setContent( $contents );
		$response->headers->set( "Content-Type", $type );

		return $response;
	}

	#[Route("/sitemap.xml", name: "sitemap_page")]
	public function sitemap_page(Request $request): Response {
		
		$searchFunctions = new searchFunctions();

		//	Get the benches associated with this query
		$benches_array = $searchFunctions->getSitemapBenches();
		
		//	Render the page
		$contents = $this->renderView("sitemap.xml.twig", [
			"url"     => $_ENV["DOMAIN"],
			"benches" => $benches_array,
		]);

		//	Create response with correct content type
		$response = new Response();
		$response->setContent( $contents );
		$response->headers->set( "Content-Type", "application/atom+xml" );

		$response->setCache([
			"etag"     => md5( $contents ),
			//	1 day.
			"max_age"  => 24*60*60,
			"s_maxage" => 24*60*60,
			"public"   => true,
		]);

		return $response;
	}
}