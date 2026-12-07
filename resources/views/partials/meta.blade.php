@php
	$metaDefaultImage = asset('images/social/vatsimuk-og.png');
	$metaTitle =
	    $metaTitle ??
	    (isset($_pageTitle) ? "VATSIM UK | {$_pageTitle}" : 'VATSIM UK | United Kingdom Division of VATSIM.net');
	$metaDescription =
	    ($metaDescription ?? '') !== ''
	        ? $metaDescription
	        : 'The United Kingdom division of VATSIM, the virtual air traffic simulation network.';
	$metaImage = $metaImage ?? $metaDefaultImage;
	$metaImageAlt = $metaImageAlt ?? 'VATSIM UK';
@endphp

<title>{{ $metaTitle }}</title>
<meta name="description" content="{{ $metaDescription }}">
<link rel="canonical" href="{{ url()->current() }}">

<meta property="og:site_name" content="VATSIM UK">
<meta property="og:locale" content="en_GB">
<meta property="og:type" content="{{ $metaType ?? 'website' }}">
<meta property="og:title" content="{{ $metaTitle }}">
<meta property="og:description" content="{{ $metaDescription }}">
<meta property="og:url" content="{{ url()->current() }}">
<meta property="og:image" content="{{ $metaImage }}">
@if ($metaImage === $metaDefaultImage)
	<meta property="og:image:width" content="1200">
	<meta property="og:image:height" content="630">
@endif
<meta property="og:image:alt" content="{{ $metaImageAlt }}">

<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{{ $metaTitle }}">
<meta name="twitter:description" content="{{ $metaDescription }}">
<meta name="twitter:image" content="{{ $metaImage }}">
<meta name="twitter:image:alt" content="{{ $metaImageAlt }}">
