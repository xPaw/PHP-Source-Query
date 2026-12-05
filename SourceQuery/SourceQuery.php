<?php
declare(strict_types=1);

/**
 * This class provides the public interface to the PHP-Source-Query library.
 *
 * @author Pavel Djundik
 *
 * @link https://xpaw.me
 * @link https://github.com/xPaw/PHP-Source-Query
 *
 * @license GNU Lesser General Public License, version 2.1
 */

namespace xPaw\SourceQuery;

use xPaw\SourceQuery\Exception\AuthenticationException;
use xPaw\SourceQuery\Exception\InvalidArgumentException;
use xPaw\SourceQuery\Exception\InvalidPacketException;
use xPaw\SourceQuery\Exception\SocketException;

/**
 * Class SourceQuery
 */
class SourceQuery
{
	/**
	 * Engines
	 */
	const GOLDSOURCE = 0;
	const SOURCE     = 1;

	/**
	 * Packets sent
	 */
	const A2A_PING      = 0x69;
	const A2S_INFO      = 0x54;
	const A2S_PLAYER    = 0x55;
	const A2S_RULES     = 0x56;
	const A2S_SERVERQUERY_GETCHALLENGE = 0x57;

	/**
	 * Packets received
	 */
	const A2A_ACK       = 0x6A;
	const S2C_CHALLENGE = 0x41;
	const S2A_INFO_SRC  = 0x49;
	const S2A_INFO_OLD  = 0x6D; // Old GoldSource, HLTV uses it (actually called S2A_INFO_DETAILED)
	const S2A_PLAYER    = 0x44;
	const S2A_RULES     = 0x45;
	const S2A_RCON      = 0x6C;

	/**
	 * Source rcon sent
	 */
	const SERVERDATA_REQUESTVALUE   = 0;
	const SERVERDATA_EXECCOMMAND    = 2;
	const SERVERDATA_AUTH           = 3;

	/**
	 * Source rcon received
	 */
	const SERVERDATA_RESPONSE_VALUE = 0;
	const SERVERDATA_AUTH_RESPONSE  = 2;

	/**
	 * Points to rcon class
	 */
	private ?BaseRcon $Rcon = null;

	/**
	 * Points to socket class
	 */
	private BaseSocket $Socket;

	/**
	 * True if connection is open, false if not
	 */
	private bool $Connected = false;

	/**
	 * Contains challenge
	 */
	private string $Challenge = '';

	/**
	 * Use old method for getting challenge number
	 */
	private bool $UseOldGetChallengeMethod = false;

	public function __construct( ?BaseSocket $Socket = null )
	{
		$this->Socket = $Socket ?? new Socket( );
	}

	public function __destruct( )
	{
		$this->Disconnect( );
	}

	/**
	 * Opens connection to server
	 *
	 * @param string $Address Server ip
	 * @param int $Port Server port
	 * @param int $Timeout Timeout period
	 * @param int $Engine Engine the server runs on (goldsource, source)
	 *
	 * @throws InvalidArgumentException
	 * @throws SocketException
	 */
	public function Connect( string $Address, int $Port, int $Timeout = 3, int $Engine = self::SOURCE ) : void
	{
		$this->Disconnect( );

		if( $Timeout <= 0 )
		{
			throw new InvalidArgumentException( 'Timeout must be a positive integer.', InvalidArgumentException::TIMEOUT_NOT_INTEGER );
		}

		$this->Socket->Open( $Address, $Port, $Timeout, $Engine );

		$this->Connected = true;
	}

	/**
	 * Forces GetChallenge to use old method for challenge retrieval because some games use outdated protocol (e.g Starbound)
	 *
	 * @param bool $Value Set to true to force old method
	 *
	 * @return bool Previous value
	 */
	public function SetUseOldGetChallengeMethod( bool $Value ) : bool
	{
		$Previous = $this->UseOldGetChallengeMethod;

		$this->UseOldGetChallengeMethod = $Value === true;

		return $Previous;
	}

	/**
	 * Closes all open connections
	 */
	public function Disconnect( ) : void
	{
		$this->Connected = false;
		$this->Challenge = '';

		$this->Socket->Close( );

		if( $this->Rcon !== null )
		{
			$this->Rcon->Close( );

			$this->Rcon = null;
		}
	}

	/**
	 * Sends ping packet to the server
	 * NOTE: This may not work on some games (TF2 for example)
	 *
	 * @throws InvalidPacketException
	 * @throws SocketException
	 *
	 * @return bool True on success, false on failure
	 */
	public function Ping( ) : bool
	{
		if( !$this->Connected )
		{
			throw new SocketException( 'Not connected.', SocketException::NOT_CONNECTED );
		}

		$this->Socket->Write( self::A2A_PING );

		try
		{
			$Buffer = $this->Socket->Read( );
		}
		catch( InvalidPacketException $Exception )
		{
			// Most modern servers ignore A2A_PING, so no reply is a failed ping rather than an error
			if( $Exception->getCode( ) === InvalidPacketException::BUFFER_EMPTY )
			{
				return false;
			}

			throw $Exception;
		}

		return $Buffer->ReadByte( ) === self::A2A_ACK;
	}

	/**
	 * Get server information
	 *
	 * @throws InvalidPacketException
	 * @throws SocketException
	 *
	 * @return array{
	 *     Protocol: int,
	 *     HostName: string,
	 *     Map: string,
	 *     ModDir: string,
	 *     ModDesc: string,
	 *     AppID?: int,
	 *     Players: int,
	 *     MaxPlayers: int,
	 *     Bots: int,
	 *     Dedicated: string,
	 *     Os: string,
	 *     Password: bool,
	 *     Secure: bool,
	 *     Version?: string,
	 *     ExtraDataFlags?: int,
	 *     GamePort?: int,
	 *     SteamID?: string|int,
	 *     SpecPort?: int,
	 *     SpecName?: string,
	 *     GameTags?: string,
	 *     GameID?: int,
	 *     Address?: string,
	 *     IsMod?: bool,
	 *     Mod?: array{
	 *         Url: string,
	 *         Download: string,
	 *         Version: int,
	 *         Size: int,
	 *         ServerSide: bool,
	 *         CustomDLL: bool
	 *     },
	 *     GameMode?: int,
	 *     WitnessCount?: int,
	 *     WitnessTime?: int
	 * } Returns an array with server information on success
	 */
	public function GetInfo( ) : array
	{
		if( !$this->Connected )
		{
			throw new SocketException( 'Not connected.', SocketException::NOT_CONNECTED );
		}

		$ExpectedTypes = [ self::S2A_INFO_SRC ];

		// Old GoldSource protocol, HLTV still uses it
		if( $this->Socket->Engine === self::GOLDSOURCE )
		{
			$ExpectedTypes[] = self::S2A_INFO_OLD;
		}

		[ $Type, $Buffer ] = $this->Request( 'GetInfo', self::A2S_INFO, $ExpectedTypes, "Source Engine Query\0" );
		$Server = [];

		if( $Type === self::S2A_INFO_OLD )
		{
			/**
			 * If we try to read data again, and we get the result with type S2A_INFO (0x49)
			 * That means this server is running dproto,
			 * Because it sends answer for both protocols
			 */

			$Server[ 'Address' ]    = $Buffer->ReadNullTermString( );
			$Server[ 'HostName' ]   = $Buffer->ReadNullTermString( );
			$Server[ 'Map' ]        = $Buffer->ReadNullTermString( );
			$Server[ 'ModDir' ]     = $Buffer->ReadNullTermString( );
			$Server[ 'ModDesc' ]    = $Buffer->ReadNullTermString( );
			$Server[ 'Players' ]    = $Buffer->ReadByte( );
			$Server[ 'MaxPlayers' ] = $Buffer->ReadByte( );
			$Server[ 'Protocol' ]   = $Buffer->ReadByte( );
			$Server[ 'Dedicated' ]  = chr( $Buffer->ReadByte( ) );
			$Server[ 'Os' ]         = chr( $Buffer->ReadByte( ) );
			$Server[ 'Password' ]   = $Buffer->ReadByte( ) === 1;
			$Server[ 'IsMod' ]      = $Buffer->ReadByte( ) === 1;

			if( $Server[ 'IsMod' ] )
			{
				$Mod = [];
				$Mod[ 'Url' ]        = $Buffer->ReadNullTermString( );
				$Mod[ 'Download' ]   = $Buffer->ReadNullTermString( );
				$Buffer->ReadNullTermString( ); // Engine version the mod was built against, most servers send an empty string
				$Mod[ 'Version' ]    = $Buffer->ReadInt32( );
				$Mod[ 'Size' ]       = $Buffer->ReadInt32( );
				$Mod[ 'ServerSide' ] = $Buffer->ReadByte( ) === 1;
				$Mod[ 'CustomDLL' ]  = $Buffer->ReadByte( ) === 1;
				$Server[ 'Mod' ] = $Mod;
			}

			$Server[ 'Secure' ]   = $Buffer->ReadByte( ) === 1;
			$Server[ 'Bots' ]     = $Buffer->ReadByte( );

			return $Server;
		}

		$Server[ 'Protocol' ]   = $Buffer->ReadByte( );
		$Server[ 'HostName' ]   = $Buffer->ReadNullTermString( );
		$Server[ 'Map' ]        = $Buffer->ReadNullTermString( );
		$Server[ 'ModDir' ]     = $Buffer->ReadNullTermString( );
		$Server[ 'ModDesc' ]    = $Buffer->ReadNullTermString( );
		$Server[ 'AppID' ]      = $Buffer->ReadInt16( );
		$Server[ 'Players' ]    = $Buffer->ReadByte( );
		$Server[ 'MaxPlayers' ] = $Buffer->ReadByte( );
		$Server[ 'Bots' ]       = $Buffer->ReadByte( );
		$Server[ 'Dedicated' ]  = chr( $Buffer->ReadByte( ) );
		$Server[ 'Os' ]         = chr( $Buffer->ReadByte( ) );
		$Server[ 'Password' ]   = $Buffer->ReadByte( ) === 1;
		$Server[ 'Secure' ]     = $Buffer->ReadByte( ) === 1;

		// The Ship (they violate query protocol spec by modifying the response)
		if( $Server[ 'AppID' ] === 2400 )
		{
			$Server[ 'GameMode' ]     = $Buffer->ReadByte( );
			$Server[ 'WitnessCount' ] = $Buffer->ReadByte( );
			$Server[ 'WitnessTime' ]  = $Buffer->ReadByte( );
		}

		$Server[ 'Version' ] = $Buffer->ReadNullTermString( );

		// Extra Data Flags
		if( $Buffer->Remaining( ) > 0 )
		{
			$Server[ 'ExtraDataFlags' ] = $Flags = $Buffer->ReadByte( );

			// S2A_EXTRA_DATA_HAS_GAME_PORT - Next 2 bytes include the game port.
			if( $Flags & 0x80 )
			{
				$Server[ 'GamePort' ] = $Buffer->ReadInt16( );
			}

			// S2A_EXTRA_DATA_HAS_STEAMID - Next 8 bytes are the steamID
			// Want to play around with this?
			// You can use https://github.com/xPaw/SteamID.php
			if( $Flags & 0x10 )
			{
				$SteamIDLower    = $Buffer->ReadUInt32( );
				$SteamIDInstance = $Buffer->ReadUInt32( ); // This gets shifted by 32 bits, which should be steamid instance
				$SteamID = 0;

				if( PHP_INT_SIZE === 4 )
				{
					if( extension_loaded( 'gmp' ) )
					{
						$SteamIDLower    = gmp_abs( $SteamIDLower );
						$SteamIDInstance = gmp_abs( $SteamIDInstance );
						$SteamID         = gmp_strval( gmp_or( $SteamIDLower, gmp_mul( $SteamIDInstance, gmp_pow( 2, 32 ) ) ) );
					}
					else
					{
						throw new \RuntimeException( 'Either 64-bit PHP installation or "gmp" module is required to correctly parse server\'s steamid.' );
					}
				}
				else
				{
					$SteamID = $SteamIDLower | ( $SteamIDInstance << 32 );
				}

				$Server[ 'SteamID' ] = $SteamID;

				unset( $SteamIDLower, $SteamIDInstance, $SteamID );
			}

			// S2A_EXTRA_DATA_HAS_SPECTATOR_DATA - Next 2 bytes include the spectator port, then the spectator server name.
			if( $Flags & 0x40 )
			{
				$Server[ 'SpecPort' ] = $Buffer->ReadInt16( );
				$Server[ 'SpecName' ] = $Buffer->ReadNullTermString( );
			}

			// S2A_EXTRA_DATA_HAS_GAMETAG_DATA - Next bytes are the game tag string
			if( $Flags & 0x20 )
			{
				$Server[ 'GameTags' ] = $Buffer->ReadNullTermString( );
			}

			// S2A_EXTRA_DATA_GAMEID - Next 8 bytes are the gameID of the server
			if( $Flags & 0x01 )
			{
				$Server[ 'GameID' ] = $Buffer->ReadUInt32( ) | ( $Buffer->ReadUInt32( ) << 32 );
			}

			if( $Buffer->Remaining( ) > 0 )
			{
				throw new InvalidPacketException( 'GetInfo: unread data? ' . $Buffer->Remaining( ) . ' bytes remaining in the buffer. Please report it to the library developer.',
					InvalidPacketException::BUFFER_NOT_EMPTY );
			}
		}

		return $Server;
	}

	/**
	 * Get players on the server
	 *
	 * @throws InvalidPacketException
	 * @throws SocketException
	 *
	 * @return array<int, array{Id: int, Name: string, Frags: int, Time: int, TimeF: string}> Returns an array with players on success
	 */
	public function GetPlayers( ) : array
	{
		if( !$this->Connected )
		{
			throw new SocketException( 'Not connected.', SocketException::NOT_CONNECTED );
		}

		$this->GetChallenge( self::A2S_PLAYER, self::S2A_PLAYER );

		[ , $Buffer ] = $this->Request( 'GetPlayers', self::A2S_PLAYER, [ self::S2A_PLAYER ] );

		$Players = [];
		$Count   = $Buffer->ReadByte( );

		while( $Count-- > 0 && $Buffer->Remaining( ) > 0 )
		{
			$Player = [];
			$Player[ 'Id' ]    = $Buffer->ReadByte( ); // PlayerID, is it just always 0?
			$Player[ 'Name' ]  = $Buffer->ReadNullTermString( );
			$Player[ 'Frags' ] = $Buffer->ReadInt32( );

			// Some servers return a bugged or intentionally huge float way above the php min/max int value
			// Causes a php warning since php 8.5 in addition to the cast overflow to PHP_INT_MIN
			// Versions below 8.5 would also return the overflow, but no error
			$Time = $Buffer->ReadFloat32( );

			if( is_nan( $Time ) )
			{
				$Player[ 'Time' ] = 0;
			}
			else if( $Time >= PHP_INT_MAX ) // PHP_INT_MAX becomes 2^63 as a float, which is itself out of range
			{
				$Player[ 'Time' ] = PHP_INT_MAX;
			}
			else if( $Time <= PHP_INT_MIN )
			{
				$Player[ 'Time' ] = PHP_INT_MIN;
			}
			else
			{
				$Player[ 'Time' ] = (int)$Time;
			}

			$Seconds = max( 0, $Player[ 'Time' ] );
			$Hours   = intdiv( $Seconds, 3600 );
			$Minutes = intdiv( $Seconds % 3600, 60 );

			$Player[ 'TimeF' ] = $Hours > 0
				? sprintf( '%02d:%02d:%02d', $Hours, $Minutes, $Seconds % 60 )
				: sprintf( '%02d:%02d', $Minutes, $Seconds % 60 );

			$Players[ ] = $Player;
		}

		return $Players;
	}

	/**
	 * Get rules (cvars) from the server
	 *
	 * @throws InvalidPacketException
	 * @throws SocketException
	 *
	 * @return array<string, string> Returns an array with rules on success
	 */
	public function GetRules( ) : array
	{
		if( !$this->Connected )
		{
			throw new SocketException( 'Not connected.', SocketException::NOT_CONNECTED );
		}

		$this->GetChallenge( self::A2S_RULES, self::S2A_RULES );

		[ , $Buffer ] = $this->Request( 'GetRules', self::A2S_RULES, [ self::S2A_RULES ] );

		$Rules = [];
		$Count = $Buffer->ReadInt16( );

		while( $Count-- > 0 && $Buffer->Remaining( ) > 0 )
		{
			$Rule  = $Buffer->ReadNullTermString( );
			$Value = $Buffer->ReadNullTermString( );

			if( strlen( $Rule ) > 0 )
			{
				$Rules[ $Rule ] = $Value;
			}
		}

		return $Rules;
	}

	/**
	 * Sends a request with the current challenge appended and reads its reply.
	 * Servers rotate challenges, when ours is rejected the request is repeated once with the new one.
	 *
	 * @param array<int> $ExpectedTypes
	 *
	 * @return array{int, Buffer} Reply type and the buffer positioned after it
	 *
	 * @throws InvalidPacketException
	 */
	private function Request( string $Method, int $Header, array $ExpectedTypes, string $Payload = '' ) : array
	{
		$this->Socket->Write( $Header, $Payload . $this->Challenge );
		$Buffer = $this->Socket->Read( );
		$Type = $this->ReadReplyType( $Buffer );

		if( $Type === self::S2C_CHALLENGE )
		{
			$this->Challenge = $this->ReadChallenge( $Buffer );

			$this->Socket->Write( $Header, $Payload . $this->Challenge );
			$Buffer = $this->Socket->Read( );
			$Type = $this->ReadReplyType( $Buffer );
		}

		if( !in_array( $Type, $ExpectedTypes, true ) )
		{
			throw new InvalidPacketException( $Method . ': Packet header mismatch. (0x' . dechex( $Type ) . ')', InvalidPacketException::PACKET_HEADER_MISMATCH );
		}

		return [ $Type, $Buffer ];
	}

	/**
	 * Reads the reply type. A banned address gets a printed message (A2A_PRINT) instead of an answer to any query.
	 *
	 * @throws AuthenticationException
	 */
	private function ReadReplyType( Buffer $Buffer ) : int
	{
		$Type = $Buffer->ReadByte( );

		if( $Type === self::S2A_RCON )
		{
			throw new AuthenticationException( trim( $Buffer->Read( ) ), AuthenticationException::BANNED );
		}

		return $Type;
	}

	/**
	 * Reads the 4 byte challenge from an S2C_CHALLENGE reply.
	 *
	 * @throws InvalidPacketException
	 */
	private function ReadChallenge( Buffer $Buffer ) : string
	{
		$Challenge = $Buffer->Read( 4 );

		if( $Challenge === '' )
		{
			throw new InvalidPacketException( 'Challenge reply is too short.', InvalidPacketException::BUFFER_EMPTY );
		}

		return $Challenge;
	}

	/**
	 * Get challenge (used for players/rules packets)
	 *
	 * @throws InvalidPacketException
	 */
	private function GetChallenge( int $Header, int $ExpectedResult ) : void
	{
		if( $this->Challenge )
		{
			return;
		}

		if( $this->UseOldGetChallengeMethod )
		{
			$Header = self::A2S_SERVERQUERY_GETCHALLENGE;
		}

		$this->Socket->Write( $Header, "\xFF\xFF\xFF\xFF" );
		$Buffer = $this->Socket->Read( );
		$Type = $this->ReadReplyType( $Buffer );

		switch( $Type )
		{
			case self::S2C_CHALLENGE:
			{
				$this->Challenge = $this->ReadChallenge( $Buffer );

				return;
			}
			case $ExpectedResult:
			{
				// Goldsource (HLTV)

				return;
			}
			case 0:
			{
				throw new InvalidPacketException( 'GetChallenge: Failed to get challenge.' );
			}
			default:
			{
				throw new InvalidPacketException( 'GetChallenge: Packet header mismatch. (0x' . dechex( $Type ) . ')', InvalidPacketException::PACKET_HEADER_MISMATCH );
			}
		}
	}

	/**
	 * Sets rcon password, for future use in Rcon()
	 *
	 * @param string $Password Rcon Password
	 *
	 * @throws AuthenticationException
	 * @throws InvalidPacketException
	 * @throws SocketException
	 */
	public function SetRconPassword( string $Password ) : void
	{
		if( !$this->Connected )
		{
			throw new SocketException( 'Not connected.', SocketException::NOT_CONNECTED );
		}

		$Rcon = match( $this->Socket->Engine )
		{
			self::GOLDSOURCE => new GoldSourceRcon( $this->Socket ),
			self::SOURCE => new SourceRcon( $this->Socket ),
			default => throw new SocketException( 'Unknown engine.', SocketException::INVALID_ENGINE ),
		};

		try
		{
			$Rcon->Open( );
			$Rcon->Authorize( $Password );
		}
		catch( \Throwable $Exception )
		{
			$Rcon->Close( );

			throw $Exception;
		}

		// Only an authorized connection is kept for Rcon() to use
		$this->Rcon = $Rcon;
	}

	/**
	 * Sends a command to the server for execution.
	 *
	 * @param string $Command Command to execute
	 *
	 * @throws AuthenticationException
	 * @throws InvalidPacketException
	 * @throws SocketException
	 *
	 * @return string Answer from server in string
	 */
	public function Rcon( string $Command ) : string
	{
		if( !$this->Connected )
		{
			throw new SocketException( 'Not connected.', SocketException::NOT_CONNECTED );
		}

		if( $this->Rcon === null )
		{
			throw new SocketException( 'You must set a RCON password before trying to execute a RCON command.', SocketException::NOT_CONNECTED );
		}

		return $this->Rcon->Command( $Command );
	}
}
