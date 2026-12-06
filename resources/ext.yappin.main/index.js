/**
 * Main module for the Yappin extension.
 *
 * This module creates a new Vue app, which handles displaying comments and allowing users
 * to post new comments. It is used on all wiki pages where comments should be displayed.
 *
 * @author Jayden Bailey <jayden@weirdgloop.org>
 */

const
	Vue = require( 'vue' ),
	App = require( './App.vue' ),
	store = require( './store.js' );

let appMounted = false;

/**
 * Mount the Vue app.
 *
 * @param {HTMLElement} container Container for the app
 * @param {number} pageId ID of the page whose comments are displayed
 * @param {boolean} isEmbedded Whether the app is mounted externally
 * @return {Object} Vue component instance
 */
function mountApp( container, pageId, isEmbedded ) {
	store.pageId = pageId;
	store.isEmbedded = isEmbedded;
	store.pageName = mw.config.get( 'wgPageName' );
	store.pageStatusReady = !isEmbedded;
	store.isDisabled = false;

	mw.commentsExt.pageName = store.pageName;

	const app = Vue.createMwApp( App );
	const instance = app.mount( container );

	appMounted = true;

	return instance;
}

/**
 * Mount a comments section for a specified page.
 *
 * Only one Yappin instance can be mounted per page.
 * This method cannot be used on pages where automatic mounting is configured
 * or on Special:Comments.
 *
 * @param {HTMLElement} container Container where the comments section is inserted
 * @param {number} pageId ID of the page whose comments are displayed
 * @return {Object} Vue component instance
 * @throws {TypeError} if the container is not a valid HTML element or the page ID is invalid
 * @throws {Error} if a Yappin instance is already mounted or configured to mount automatically
 */
function mount( container, pageId ) {
	pageId = Number( pageId );

	if ( !container || container.nodeType !== Node.ELEMENT_NODE ) {
		throw new TypeError( 'A valid container element is required.' );
	}

	if ( !Number.isSafeInteger( pageId ) || pageId <= 0 ) {
		throw new TypeError( 'A valid page ID is required.' );
	}

	if (
		mw.config.get( 'wgYappinAutoMount' ) === true ||
		appMounted ||
		store.isSpecialComments ||
		document.getElementById( 'ext-comments-container' )
	) {
		throw new Error( 'A Yappin comments section is already mounted or configured to mount automatically.' );
	}

	const mountPoint = document.createElement( 'div' );
	mountPoint.id = 'ext-comments-container';
	container.appendChild( mountPoint );

	try {
		return mountApp( mountPoint, pageId, true );
	} catch ( e ) {
		mountPoint.remove();
		throw e;
	}
}

/**
 * @return {void}
 */
function initApp() {
	if (
		mw.config.get( 'wgYappinAutoMount' ) !== true ||
		appMounted ||
		document.getElementById( 'ext-comments-container' )
	) {
		return;
	}

	const bodyContent = document.getElementById( 'bodyContent' );
	const pageId = mw.config.get( 'wgArticleId' );

	if ( !bodyContent || ( !store.isSpecialComments && !pageId ) ) {
		return;
	}

	const container = document.createElement( 'div' );
	container.id = 'ext-comments-container';
	bodyContent.appendChild( container );

	mountApp( container, pageId, false );
}

mw.commentsExt = mw.commentsExt || {};
mw.commentsExt.mount = mount;

$( () => {
	// Create the Vue app
	initApp();
} );
