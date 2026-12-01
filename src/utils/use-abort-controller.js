/**
 * One AbortController per panel, so a running generation can be stopped from the UI and is
 * cancelled automatically when the panel unmounts (switching tabs or closing the sidebar).
 */
import { useRef, useEffect, useCallback } from '@wordpress/element';

/**
 * @return {{begin: function(): AbortSignal, stop: function(): void}} `begin` cancels any request
 *         still running and returns a fresh signal; `stop` cancels the current one.
 */
export default function useAbortController() {
	const controller = useRef( null );

	const stop = useCallback( () => {
		if ( controller.current ) {
			controller.current.abort();
			controller.current = null;
		}
	}, [] );

	const begin = useCallback( () => {
		stop();
		controller.current = new AbortController();
		return controller.current.signal;
	}, [ stop ] );

	useEffect( () => stop, [ stop ] );

	return { begin, stop };
}
