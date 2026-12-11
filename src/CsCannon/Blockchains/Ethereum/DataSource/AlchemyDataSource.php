<?php

namespace CsCannon\Blockchains\Ethereum\DataSource;

use CsCannon\Balance;
use CsCannon\Blockchains\BlockchainAddress;
use CsCannon\Blockchains\BlockchainContractFactory;
use CsCannon\Blockchains\BlockchainContractStandard;
use CsCannon\Blockchains\BlockchainDataSource;
use CsCannon\Blockchains\Contracts\ERC20;
use CsCannon\Blockchains\Ethereum\EthereumContract;
use CsCannon\Blockchains\Ethereum\EthereumContractFactory;
use CsCannon\Blockchains\Ethereum\Interfaces\ERC721;
use CsCannon\Blockchains\Polygon\DataSource\stdClass;
use CsCannon\Blockchains\Polygon\PolygonContract;
use CsCannon\Blockchains\Polygon\PolygonContractFactory;
use CsCannon\SandraManager;
use Exception;
use SandraCore\ForeignEntityAdapter;

/**
 * Created by EverdreamSoft.
 * User: Ranjit
 * Date: 03.21.24
 * Time: 09:55
 */
class AlchemyDataSource extends BlockchainDataSource
{

    const NETWORK_MAINNET = "eth-mainnet";

    const NETWORK_ETH_MAIN = "eth-mainnet";
    const NETWORK_POLYGON_MAIN = "polygon-mainnet";
    const NETWORK_MUMBAI = "polygon-mumbai";
    protected static $name = 'Alchemy' ;



    public static $apiKey = '2U3ERhEqMX2qjwpNjadYJTCCDWgQRCiK';
    public static $network = "polygon-mumbai";

    /**
     * @param string $apiKey
     */
    public static function setApiKey(string $apiKey): void
    {
        self::$apiKey = $apiKey;
    }

    /**
     * @throws Exception
     */
    public static function getEvents($contract = null, $batchMax = 1000, $offset = 0, $address = null): ForeignEntityAdapter
    {
        throw new Exception("Not implemented");
    }

    /**
     * @throws Exception
     */
    public static function getBalance(BlockchainAddress $address, $limit, $offset, string $network = AlchemyDataSource::NETWORK_MAINNET): Balance
    {
        return self::getBalanceForContract($address, array(), $limit, null, $network);
    }

    /**
     * @throws Exception
     */
    public static function getBalanceForContract(BlockchainAddress $address, array $contracts, $pageSize = 100, $pageKey = null, string $network = AlchemyDataSource::NETWORK_ETH_MAIN): Balance
    {
        $contractList = "";
        foreach ($contracts as $contract) {
            $contractList = $contractList . "&contractAddresses[]=" . $contract->getId();
        }
        $headers = "'accept': 'application/json'";

        $url = "https://" . $network
            . ".g.alchemy.com/nft/v2/" . AlchemyDataSource::$apiKey
            . "/getNFTsForOwner?"
            . "owner=" . $address->getAddress()
            . "&withMetadata=false&orderBy=transferTime"
            . "&pageSize=" . $pageSize
            . $contractList;

        $foreignArray = [];

        do {
            $pagedUrl = $url . (($pageKey) ? "&pageKey=" . $pageKey : "");
            $adapter = new  ForeignEntityAdapter($pagedUrl, "ownedNfts", SandraManager::getSandra(), $headers);
            $pageKey = $adapter->foreignRawArray["pageKey"] ?? null;
            //URL
            //https://eth-mainnet.g.alchemy.com/nft/v2/{apiK}/getNFTsForOwner?owner=0xcB4472348cBd828dEAa5bc360aEcdcFC87332C79&withMetadata=false&orderBy=transferTime&pageSize=100&contractAddresses
            //die($pagedUrl);
            if (isset($adapter->foreignRawArray["ownedNfts"]))
                $foreignArray = array_merge($foreignArray, $adapter->foreignRawArray["ownedNfts"]);

        } while ($pageKey != null);


        $foreignAdapter = new ForeignEntityAdapter("", null, SandraManager::getSandra(), "", $foreignArray);
        $foreignAdapter->flatSubEntity('contract', 'contract');
        $foreignAdapter->flatSubEntity('id', 'id');
        $foreignAdapter->adaptToLocalVocabulary(array(
            'contract.address' => 'contract',
            'id.tokenId' => "tokenId",
            'balance' => "quantity",
        ));
        $foreignAdapter->populate();
        $tokensEntities = $foreignAdapter->getEntities();

        $balance = new Balance();
        $balance->address = $address;

        $contractsFound = [];
        foreach ($tokensEntities as $token) {
            $contractAddress = $token->get('contract');
            if (!is_null($contractAddress) && !in_array($contractAddress, $contractsFound)) {
                $contractsFound[] = $contractAddress;
            }
        }

        if (count($contractsFound) == 0) {
            return $balance;
        }

        // Resolve each contract once: a lookup per token meant one database round trip per NFT,
        // several minutes for a pool holding a few hundred cards.
        $contracts = [];
        foreach ($contractsFound as $contractAddress) {
            $contractFactory = new EthereumContractFactory();
            $contracts[strtolower($contractAddress)] = $contractFactory->get($contractAddress);
        }

        foreach ($tokensEntities as $token) {
            /** @var EthereumContract $contract */
            $contract = $contracts[strtolower((string)$token->get("contract"))] ?? null;
            if ($contract) {
                $tokenId = self::tokenIdToDecimalString((string)$token->get('tokenId'));
                if ($tokenId === null) continue;

                $standard = ERC721::init($tokenId);
                $balance->addContractToken($contract, $standard, $token->get('quantity'));
            }
        }

        return $balance;

    }

    public static function getTokenIdFromTx(string $blockchainName, string $txHash, string $network = AlchemyDataSource::NETWORK_MAINNET): ?array
    {
        $data = ["status" => "pending"];
        $receipt = AlchemyDataSource::getTransactionReceipt($txHash, $network);

        if ($receipt === null) {
            return $data;
        }

        if (isset($receipt['status'])) {
            if ($receipt['status'] === '0x1') {
                $data['status'] = 'completed';
            } else {
                $data['status'] = 'failed';
                return $data;
            }
        }

        if (isset($receipt["logs"])) {
            foreach ($receipt["logs"] as $log) {
                try {
                    $decodedLog = AlchemyDataSource::decodeTransferLog($log["topics"]);
                    if ($decodedLog) {
                        $data["transfers"][] = $decodedLog;
                    }
                } catch (Exception $e) {
                }
            }
        }

        return $data;
    }

    //solidification 2025 this fuction should be deprecated as $blockchainName is not used. It's kept for backwards compatibility
    public static function getTransactionStatus(string $blockchainName, string $txHash, string $network = AlchemyDataSource::NETWORK_MAINNET): ?string
    {

        $receipt = AlchemyDataSource::getTransactionReceipt($txHash, $network);

        if ($receipt === null) {
            return null;
        }

        if (isset($receipt['status'])) {
            if ($receipt['status'] === '0x1') {
                return "true";
            } else {
                return "false";
            }
        } else {
            return null;
        }
    }

    /**
     * @throws Exception
     */
    public static function getTransactionDetails(string $blockchainName, string $txHash, $network = AlchemyDataSource::NETWORK_MAINNET)
    {
        $response = self::getTransactionReceipt($txHash,$network);

    }

    public static function getERC20Tokens(string $address, string $network = AlchemyDataSource::NETWORK_ETH_MAIN)
    {

        $url = "https://" . $network
            . ".g.alchemy.com/v2/" . AlchemyDataSource::$apiKey;

        $headers = [
            "Accept: application/json",
            "Content-Type: application/json"
        ];

        $data = [
            "id" => 1,
            "jsonrpc" => "2.0",
            "method" => "alchemy_getTokenBalances",
            "params" => [
                $address,
                "erc20"
            ]
        ];

        $ch = curl_init($url);

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));

        $response = curl_exec($ch);

        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);
            return null;
        }

        curl_close($ch);
        $responseData = json_decode($response, true);

        if (isset($responseData['error'])) {
            return null;
        }

        if (isset($responseData['result'])) {
            return $responseData['result'];
        }

        return null;

    }

    public static function getERC20ContractMetaData(string $contract, string $network = AlchemyDataSource::NETWORK_ETH_MAIN)
    {

        $url = "https://" . $network
            . ".g.alchemy.com/v2/" . AlchemyDataSource::$apiKey;

        $headers = [
            "Accept: application/json",
            "Content-Type: application/json"
        ];

        $data = [
            "id" => 1,
            "jsonrpc" => "2.0",
            "method" => "alchemy_getTokenMetadata",
            "params" => [
                $contract
            ]
        ];

        $ch = curl_init($url);

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));

        $response = curl_exec($ch);

        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);
            return null;
        }

        curl_close($ch);
        $responseData = json_decode($response, true);

        if (isset($responseData['error'])) {
            return null;
        }

        if (isset($responseData['result'])) {
            return $responseData['result'];
        }

        return null;

    }

    private static function getLatestBlockNumber(string $network = AlchemyDataSource::NETWORK_MAINNET): ?string
    {
        $url = "https://" . $network . ".g.alchemy.com/v2/" . AlchemyDataSource::$apiKey;

        $headers = [
            "Accept: application/json",
            "Content-Type: application/json"
        ];

        $data = [
            "id" => 1,
            "jsonrpc" => "2.0",
            "method" => "eth_blockNumber",
            "params" => []
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));

        $response = curl_exec($ch);
        curl_close($ch);

        if ($response === false) {
            return null;
        }

        $responseData = json_decode($response, true);
        return $responseData['result'] ?? null;
    }

    public static function getDecodedTransaction($hash, $network = AlchemyDataSource::NETWORK_MAINNET, ?BlockchainContractStandard $standard = null, $decimals = 8){
        $transaction = self::getTransactionReceipt($hash,$network);

        if (!$transaction) {
            return null;
        }

        $transferSig = strtolower('0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef');
        $transferLog = null;

        foreach ($transaction['logs'] as $log) {
            if (strtolower($log['topics'][0]) === $transferSig) {
                $transferLog = $log;
                break;
            }
        }

        if (!$transferLog) {
            return null;
        }

        // Parse ERC20 transfer data
        $fromAddress = '0x' . substr($transferLog['topics'][1], 26);
        $toAddress = '0x' . substr($transferLog['topics'][2], 26);
        $amountHex = $transferLog['data'];
        $rawAmount = gmp_init($amountHex, 16);

        // Convert amount based on decimals
        $adjustedAmount = gmp_div($rawAmount, gmp_pow(10, $decimals));
        $quantity = gmp_strval($adjustedAmount);

        $result = new \stdClass();
        $result->hash = $transaction['transactionHash'] ?? null;
        $result->src_address = $fromAddress;
        $result->dst_address = $toAddress;
        $result->contract = $transferLog['address'];
        $result->quantity = gmp_intval($adjustedAmount);
        $result->time = time(); // Should be replaced with actual block timestamp

        // Calculate confirmations
        $latestBlock = self::getLatestBlockNumber($network);
        $transactionBlock = $transaction['blockNumber'];
        if ($latestBlock && $transactionBlock) {
            $latestBlockDec = hexdec($latestBlock);
            $transactionBlockDec = hexdec($transactionBlock);
            $result->confirmations = $latestBlockDec - $transactionBlockDec;
        } else {
            $result->confirmations = 0;
        }

        return $result;
    }

    private static function getTransactionReceipt(string $txHash, string $network = AlchemyDataSource::NETWORK_MAINNET)
    {
        $url = "https://" . $network
            . ".g.alchemy.com/v2/" . AlchemyDataSource::$apiKey;

        $headers = [
            "Accept: application/json",
            "Content-Type: application/json"
        ];

        $data = [
            "id" => 1,
            "jsonrpc" => "2.0",
            "method" => "eth_getTransactionReceipt",
            "params" => [
                $txHash
            ]
        ];

        $ch = curl_init($url);

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));

        $response = curl_exec($ch);





        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);
            return null;
        }

        curl_close($ch);

        $responseData = json_decode($response, true);
        
        if (!$responseData || !isset($responseData['result'])) {
            return null;
        }

        return $responseData['result'];
    }

    private static function decodeTransferLog($topics): ?array
    {

        if ($topics == null) return null;

        // Transfer event signature, we should use ABI here, but how do you get the ABI?? and how to decode, current ethereum plugins for php are
        // compatible with php 7?
        $transferEventSig = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

        if (strtolower($topics[0]) !== $transferEventSig) {
            return null;
        }

        $from = '0x' . substr($topics[1], 26);
        $to = '0x' . substr($topics[2], 26);
        $tokenId = hexdec(substr($topics[3], 26));

        return [
            'from' => $from,
            'to' => $to,
            'tokenId' => $tokenId
        ];
    }

    /**
     * A token id as Alchemy gives it, as a decimal string. getNFTsForOwner answers in decimal
     * ("12") when called withMetadata=false, as here, and in hex ("0x...0c") with metadata:
     * only a 0x prefix says hex. Reading "12" as hex gave token 18, so every Ethereum card
     * of a wallet showed up as another card.
     */
    public static function tokenIdToDecimalString(string $tokenId): ?string
    {
        $tokenId = trim($tokenId);
        if (preg_match('/^0x/i', $tokenId)) return self::hexToDecimalString($tokenId);
        if ($tokenId === '' || !ctype_digit($tokenId)) return null;

        $tokenId = ltrim($tokenId, '0');

        return $tokenId === '' ? '0' : $tokenId;
    }

    /**
     * Convert a hex token id ("0x1a") to a decimal string.
     * hexdec() turns ids above PHP_INT_MAX into floats, which ERC721::init() silently drops.
     */
    public static function hexToDecimalString(string $hex): ?string
    {
        $hex = strtolower(preg_replace('/^0x/i', '', trim($hex)));
        if ($hex === '' || !ctype_xdigit($hex)) return null;

        $hex = ltrim($hex, '0');
        if ($hex === '') return '0';
        if (strlen($hex) <= 15) return (string)hexdec($hex);

        if (function_exists('gmp_init')) return gmp_strval(gmp_init($hex, 16), 10);

        // base-16 to base-10 long arithmetic on a digit array
        $decimal = [0];
        foreach (str_split($hex) as $char) {
            $carry = hexdec($char);
            for ($i = 0; $i < count($decimal); $i++) {
                $value = $decimal[$i] * 16 + $carry;
                $decimal[$i] = $value % 10;
                $carry = intdiv($value, 10);
            }
            while ($carry > 0) {
                $decimal[] = $carry % 10;
                $carry = intdiv($carry, 10);
            }
        }
        return implode('', array_reverse($decimal));
    }
}
