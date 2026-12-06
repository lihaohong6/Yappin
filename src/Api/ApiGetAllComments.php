<?php

namespace MediaWiki\Extension\Yappin\Api;

use InvalidArgumentException;
use MediaWiki\Extension\Yappin\CommentsPager;
use MediaWiki\Extension\Yappin\Models\CommentControlStatus;
use MediaWiki\Extension\Yappin\Specials\SpecialCommentControl;
use MediaWiki\Extension\Yappin\Utils;
use MediaWiki\MediaWikiServices;
use MediaWiki\Rest\HttpException;
use MediaWiki\Rest\LocalizedHttpException;
use MediaWiki\Rest\Response;
use MediaWiki\Rest\SimpleHandler;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\ActorStore;
use Wikimedia\Message\MessageValue;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\ParamValidator\TypeDef\NumericDef;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\LBFactory;

class ApiGetAllComments extends SimpleHandler {
	/**
	 * @var TitleFactory
	 */
	private TitleFactory $titleFactory;

	/**
	 * @var ActorStore
	 */
	private ActorStore $actorStore;

	private IReadableDatabase $dbr;

	public function __construct(
		TitleFactory $titleFactory,
		ActorStore $actorStore,
		LBFactory $factory
	) {
		$this->titleFactory = $titleFactory;
		$this->actorStore = $actorStore;
		$this->dbr = $factory->getReplicaDatabase();
	}

	/**
	 * @param array $r A result row from CommentsPager
	 * @return array
	 */
	private function getCommentDataFromResult( array $r ) {
		return $r['c']->toArray() + [
			'children' => [],
			'userRating' => $r[ 'ur' ],
			'ours' => $r[ 'ours' ],
			'page' => $r[ 'p' ],
			'numChildren' => $r[ 'num_children' ]
		];
	}

	/**
	 * @return Response
	 * @throws HttpException
	 */
	public function run() {
		$params = $this->getValidatedParams();
		$pageid = $params[ 'pageid' ];
		$pageInfo = null;

		if ( $pageid !== null ) {
			$title = $this->titleFactory->newFromID( $pageid );
			if ( !$title || !$title->exists() ) {
				throw new HttpException( "Page with ID $pageid does not exist", 400 );
			}

			$config = MediaWikiServices::getInstance()->getMainConfig();
			$status = SpecialCommentControl::getControlStatus( $title );

			$pageInfo = [
				'pageName' => $title->getPrefixedDBkey(),
				'enabled' => Utils::isCommentsEnabled( $config, $title ) &&
					$status !== CommentControlStatus::DISABLED,
				'readOnly' => $config->get( 'YappinReadOnly' ) ||
					$status === CommentControlStatus::READ_ONLY ||
					Utils::canUserComment( $this->getAuthority() ) !== true
			];
		}

		$showDeleted = Utils::canUserModerate( $this->getAuthority() );

		$targetActor = null;
		$targetUserName = trim( $params[ 'user' ] ?? '' );
		if ( $targetUserName !== '' ) {
			$targetActor = $this->actorStore->findActorIdByName( $targetUserName, $this->dbr );
			if ( $targetActor === null ) {
				return $this->getResponseFactory()->createJson( [
					'query' => [],
					'comments' => [],
					'isMod' => $showDeleted,
					'page' => $pageInfo
				] );
			}
		}

		// Do not use ActorStore::acquireActorId, otherwise a new actor ID will be made for every anonymous page view
		$actor = $this->actorStore->findActorId( $this->getAuthority()->getUser(), $this->dbr );

		$pager = new CommentsPager(
			[
				'includeDeleted' => $showDeleted
			],
			$actor,
			$params[ 'sort' ],
			$targetActor
		);

		$comments = [];
		$childComments = [];

		$limit = (int)$params[ 'limit' ];

		$continue = $params[ 'continue' ];

		$pager->setLimit( $limit );
		try {
			$pager->setContinue( $continue );
		} catch ( InvalidArgumentException ) {
			throw new LocalizedHttpException(
				new MessageValue( 'apierror-badcontinue' ), 400
			);
		}

		if ( $pageid !== null ) {
			$res = $pager->fetchResultsForPage( $pageid, true );

			foreach ( $res as $r ) {
				if ( $r['c']->mParentId !== null ) {
					// If this is a child comment, add it to the child comments array for processing later
					$childComments[] = $r;
				} else {
					$comments[] = $this->getCommentDataFromResult( $r );
				}
			}

			// Process all the child comments, nesting them under their parents
			foreach ( $childComments as $child ) {
				foreach ( $comments as $index => $topLevelComment ) {
					if ( $topLevelComment[ 'id' ] === $child['c']->mParentId ) {
						$comments[ $index ][ 'children' ][] = $this->getCommentDataFromResult( $child );
					}
				}
			}
		} else {
			$res = $pager->fetchAllResults();
			foreach ( $res as $r ) {
				$comments[] = $this->getCommentDataFromResult( $r );
			}
		}

		$continue = $pager->getContinue();

		return $this->getResponseFactory()->createJson( [
			'query' => [
				'limit' => $limit,
				'continue' => $continue
			],
			'comments' => $comments,
			// Piggyback off this API call to return some extra info about the logged in user which the UI will use
			'isMod' => $showDeleted,
			'page' => $pageInfo
		] );
	}

	/** @inheritDoc */
	public function getParamSettings() {
		return [
			'pageid' => [
				self::PARAM_SOURCE => 'path',
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => false
			],
			'limit' => [
				self::PARAM_SOURCE => 'query',
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => false,
				ParamValidator::PARAM_DEFAULT => 10,
				NumericDef::PARAM_MIN => 1,
				NumericDef::PARAM_MAX => 100,
				NumericDef::PARAM_IGNORE_RANGE => true
			],
			'continue' => [
				self::PARAM_SOURCE => 'query',
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => false,
				ParamValidator::PARAM_DEFAULT => null
			],
			'sort' => [
				self::PARAM_SOURCE => 'query',
				ParamValidator::PARAM_TYPE => [
					CommentsPager::SORT_RATING_ASC,
					CommentsPager::SORT_RATING_DESC,
					CommentsPager::SORT_DATE_ASC,
					CommentsPager::SORT_DATE_DESC
				],
				ParamValidator::PARAM_REQUIRED => false,
				ParamValidator::PARAM_DEFAULT => CommentsPager::SORT_DATE_DESC
			],
			'user' => [
				self::PARAM_SOURCE => 'query',
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => false,
				ParamValidator::PARAM_DEFAULT => null
			]
		];
	}
}
