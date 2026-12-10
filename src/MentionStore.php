<?php

namespace AtMentions;

use DateInterval;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\RevisionStore;
use MediaWiki\Title\Title;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentity;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

class MentionStore {

	/** @var ILoadBalancer */
	private $loadBalancer;

	/** @var UserFactory */
	private $userFactory;

	/** @var RevisionStore */
	private $revisionStore;

	/** @var ActorNormalization */
	private $actorNormalization;

	/** @var array */
	protected $conds = [];

	/**
	 * @param ILoadBalancer $loadBalancer
	 * @param UserFactory $userFactory
	 * @param RevisionStore $revisionStore
	 * @param ActorNormalization $actorNormalization
	 */
	public function __construct(
		ILoadBalancer $loadBalancer, UserFactory $userFactory, RevisionStore $revisionStore,
		ActorNormalization $actorNormalization
	) {
		$this->loadBalancer = $loadBalancer;
		$this->userFactory = $userFactory;
		$this->revisionStore = $revisionStore;
		$this->actorNormalization = $actorNormalization;
	}

	/**
	 * @param UserIdentity $user
	 * @param Title $title
	 *
	 * @return bool
	 */
	public function removeMention( UserIdentity $user, Title $title ): bool {
		$db = $this->loadBalancer->getConnection( DB_PRIMARY );
		$actorId = $this->actorNormalization->findActorId( $user, $db );
		if ( $actorId === null ) {
			// No actor, no mentions to remove
			return true;
		}
		return $db->delete(
			'user_mentions',
			[
				'um_actor' => $actorId,
				'um_page' => $title->getArticleID()
			],
			__METHOD__
		);
	}

	/**
	 * @param int $pageId
	 *
	 * @return bool
	 */
	public function removeMentionsForPageId( int $pageId ): bool {
		$db = $this->loadBalancer->getConnection( DB_PRIMARY );
		return $db->delete(
			'user_mentions',
			[
				'um_page' => $pageId
			],
			__METHOD__
		);
	}

	/**
	 * @param UserIdentity $user
	 * @param RevisionRecord $revisionRecord
	 * @param UserIdentity $actor
	 *
	 * @return bool
	 */
	public function addMention( UserIdentity $user, RevisionRecord $revisionRecord, UserIdentity $actor ): bool {
		$db = $this->loadBalancer->getConnection( DB_PRIMARY );
		return $db->insert(
			'user_mentions',
			[
				'um_user' => $user->getId(),
				'um_actor' => $this->getActorId( $user, $db ),
				'um_page' => $revisionRecord->getPageId(),
				'um_rev' => $revisionRecord->getId(),
				'um_author' => $actor->getId(),
				'um_author_actor' => $this->getActorId( $actor, $db ),
			],
			__METHOD__
		);
	}

	/**
	 * @param UserIdentity $user
	 * @param RevisionRecord $revisionRecord
	 * @param UserIdentity $actor
	 *
	 * @return bool
	 */
	public function updateMention( UserIdentity $user, RevisionRecord $revisionRecord, UserIdentity $actor ): bool {
		$db = $this->loadBalancer->getConnection( DB_PRIMARY );
		$userActorId = $this->actorNormalization->findActorId( $user, $db );
		if ( $userActorId === null ) {
			// No actor, no mentions to update
			return true;
		}
		return $db->update(
			'user_mentions',
			[
				'um_rev' => $revisionRecord->getId(),
				'um_author' => $actor->getId(),
				'um_author_actor' => $this->getActorId( $actor, $db ),
			],
			[
				'um_actor' => $userActorId,
				'um_page' => $revisionRecord->getPageId()
			],
			__METHOD__
		);
	}

	/**
	 * @param RevisionRecord $revisionRecord
	 *
	 * @return bool
	 */
	public function moveMentions( RevisionRecord $revisionRecord ): bool {
		$db = $this->loadBalancer->getConnection( DB_PRIMARY );
		return $db->update(
			'user_mentions',
			[
				'um_rev' => $revisionRecord->getId(),
			],
			[
				'um_page' => $revisionRecord->getPageId()
			],
			__METHOD__
		);
	}

	/**
	 * @param Title $title
	 *
	 * @return $this
	 */
	public function forPage( Title $title ): MentionStore {
		$this->conds['um_page'] = $title->getArticleID();
		return $this;
	}

	/**
	 * @param UserIdentity $user
	 *
	 * @return $this
	 */
	public function forUser( UserIdentity $user ): MentionStore {
		$this->conds['um_actor'] = $this->findActorIdForCondition( $user );
		return $this;
	}

	/**
	 * @param UserIdentity $actor
	 *
	 * @return $this
	 */
	public function forActor( UserIdentity $actor ): MentionStore {
		$this->conds['um_author_actor'] = $this->findActorIdForCondition( $actor );
		return $this;
	}

	/**
	 * @param DateInterval $dateInterval
	 *
	 * @return $this
	 */
	public function since( DateInterval $dateInterval ): MentionStore {
		$db = $this->loadBalancer->getConnection( DB_PRIMARY );
		$now = new \DateTime();
		$now->sub( $dateInterval );
		$this->conds[] = 'rev_timestamp > ' . $db->addQuotes( $db->timestamp( $now->format( 'YmdHis' ) ) );
		return $this;
	}

	/**
	 * @param array|null $conds
	 *
	 * @return Mention[]
	 */
	public function query( $conds = [] ): array {
		$db = $this->loadBalancer->getConnection( DB_PRIMARY );
		$res = $db->select(
			[ 'user_mentions', 'revision', 'mentioned' => 'actor', 'author' => 'actor' ],
			[
				'um_actor',
				'um_page',
				'um_rev',
				'um_author_actor',
				'rev_timestamp',
				'user_actor_user' => 'mentioned.actor_user',
				'user_actor_name' => 'mentioned.actor_name',
				'author_actor_user' => 'author.actor_user',
				'author_actor_name' => 'author.actor_name',
			],
			array_merge( $this->conds, $conds ),
			__METHOD__,
			[],
			[
				'revision' => [
					'INNER JOIN',
					[
						'rev_id = um_rev',
					]
				],
				'mentioned' => [ 'INNER JOIN', 'mentioned.actor_id = um_actor' ],
				'author' => [ 'LEFT JOIN', 'author.actor_id = um_author_actor' ],
			]
		);
		$this->conds = [];

		$mentions = [];
		foreach ( $res as $row ) {
			$mention = $this->mentionFromRow( $row );
			if ( $mention instanceof Mention ) {
				$mentions[] = $mention;
			}
		}
		return $mentions;
	}

	/**
	 * @param \stdClass $row
	 *
	 * @return Mention|null
	 */
	private function mentionFromRow( \stdClass $row ): ?Mention {
		$user = $this->userFactory->newFromAnyId(
			$row->user_actor_user, $row->user_actor_name, $row->um_actor
		);
		$actor = $row->author_actor_name !== null ?
			$this->userFactory->newFromAnyId(
				$row->author_actor_user, $row->author_actor_name, $row->um_author_actor
			) :
			$this->userFactory->newAnonymous();
		$revision = $this->revisionStore->getRevisionById( $row->um_rev );
		if ( $revision instanceof RevisionRecord ) {
			return new Mention( $user, $revision, $actor );
		}
		return null;
	}

	/**
	 * @param UserIdentity $user
	 * @param IDatabase $db
	 *
	 * @return int
	 */
	private function getActorId( UserIdentity $user, IDatabase $db ): int {
		return $user->isRegistered() ? $this->actorNormalization->acquireActorId( $user, $db ) : 0;
	}

	/**
	 * @param UserIdentity $user
	 *
	 * @return int
	 */
	private function findActorIdForCondition( UserIdentity $user ): int {
		$db = $this->loadBalancer->getConnection( DB_PRIMARY );
		// Users without an actor cannot have mentions; -1 never matches
		return $this->actorNormalization->findActorId( $user, $db ) ?? -1;
	}
}
