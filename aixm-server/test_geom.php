<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Services\Aixm\Geometry\GmlGeometryParser;

$parser = new GmlGeometryParser();

$ns = 'xmlns:aixm="http://www.aixm.aero/schema/5.1.1" xmlns:gml="http://www.opengis.net/gml/3.2"';

// Point
$pointXml = '<aixm:ElevatedPoint '.$ns.' srsName="urn:ogc:def:crs:EPSG::4326" gml:id="ePAkvinSARUnit">
  <gml:pos>52.618333333 -32.919999999</gml:pos>
</aixm:ElevatedPoint>';
$el = new SimpleXMLElement($pointXml);
$result = $parser->parse($el);
echo "POINT: "; var_export($result); echo "\n\n";

// Curve
$curveXml = '<aixm:Curve '.$ns.' srsName="urn:ogc:def:crs:EPSG::4326" gml:id="CAlertACR001">
  <gml:segments>
    <gml:GeodesicString>
      <gml:posList>47.4 -41.6 47.45384232494095 -41.49475160936019 48.0 -40.0</gml:posList>
    </gml:GeodesicString>
  </gml:segments>
</aixm:Curve>';
$el = new SimpleXMLElement($curveXml);
$result = $parser->parse($el);
echo "CURVE: "; var_export($result); echo "\n\n";

// Surface (FIR boundary, closed ring)
$surfaceXml = '<aixm:Surface '.$ns.' srsName="urn:ogc:def:crs:EPSG::4326" gml:id="SFIRAMSWELL">
  <gml:patches>
    <gml:PolygonPatch>
      <gml:exterior>
        <gml:Ring>
          <gml:curveMember>
            <gml:Curve gml:id="CFIRAMSWELL">
              <gml:segments>
                <gml:GeodesicString>
                  <gml:posList>57.0833333333333 -40.0 52.85 -41.7833333333333 48.4666666666667 -41.3333333333333 44.0333333333333 -40.0 42.6 -37.0 40.7333333333333 -37.1833333333333 41.4 -30.05 43.5166666666667 -21.1333333333333 56.6666666666667 -21.1333333333333 57.0833333333333 -40.0</gml:posList>
                </gml:GeodesicString>
              </gml:segments>
            </gml:Curve>
          </gml:curveMember>
        </gml:Ring>
      </gml:exterior>
    </gml:PolygonPatch>
  </gml:patches>
</aixm:Surface>';
$el = new SimpleXMLElement($surfaceXml);
$result = $parser->parse($el);
echo "SURFACE: "; echo substr($result['wkt'], 0, 120) . "... type=" . $result['geometry_type'] . "\n\n";

// CircleByCenterPoint
$circleXml = '<aixm:Curve '.$ns.' srsName="urn:ogc:def:crs:EPSG::4326" gml:id="C1">
  <gml:segments>
    <gml:CircleByCenterPoint numArc="1">
      <gml:pos>50.0 10.0</gml:pos>
      <gml:radius uom="M">5000</gml:radius>
    </gml:CircleByCenterPoint>
  </gml:segments>
</aixm:Curve>';
$el = new SimpleXMLElement($circleXml);
$result = $parser->parse($el);
echo "CIRCLE: type=" . $result['geometry_type'] . " points=" . substr_count($result['wkt'], ',') . "\n";
echo substr($result['wkt'], 0, 150) . "\n";
