<?php

	// Funktion zur Umwandlung der GUID in ein Format ohne Bindestriche
	function convertGuid($guid) {
		// Überprüfe, ob die GUID Bindestriche enthält
		if (strpos($guid, '-') !== false) {
			// Entferne alle Bindestriche
			return str_replace('-', '', $guid);
		}
		// Falls keine Bindestriche vorhanden sind, wird die GUID unverändert zurückgegeben
		return $guid;
	}
?>